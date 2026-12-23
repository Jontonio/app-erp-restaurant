<?php

namespace App\Services\Carta;

use App\Enums\CanalVenta;
use App\Enums\TipoProducto;
use App\Models\Auditoria;
use App\Models\GrupoOpciones;
use App\Models\Local;
use App\Models\Precio;
use App\Models\Producto;
use App\Models\ProductoLocal;
use App\Models\Variante;
use Illuminate\Support\Facades\DB;

/**
 * Guarda un producto: sus datos comunes a la empresa y cómo lo vende un local.
 *
 * @phpstan-type DatosVariante array{id: ?int, nombre: string, activo: bool, precios: array<string, ?string>}
 * @phpstan-type DatosGrupo array{id: ?int, nombre: string, minimo: int, maximo: int, opciones: list<array{id: ?int, nombre: string, costo_extra: string}>}
 */
class GuardarProducto
{
    public function __construct(private PublicarCarta $publicarCarta) {}

    /**
     * @param  array{categoria_id: int, tipo: TipoProducto, nombre: string, nombre_corto: ?string, descripcion: ?string, foto: ?string, activo: bool, sinonimos: list<string>, grupos: list<DatosGrupo>, componentes: list<array{variante_id: int, cantidad: int}>}|null  $comun  Nulo si el autor solo puede cambiar su local
     * @param  list<DatosVariante>  $variantes  Con $comun nulo solo se usan sus precios
     * @param  array{estacion_id: ?int, disponible: bool}  $enLocal
     */
    public function handle(Producto $producto, ?array $comun, array $variantes, Local $local, array $enLocal): Producto
    {
        return DB::transaction(function () use ($producto, $comun, $variantes, $local, $enLocal): Producto {
            $this->sinPublicar($producto, $comun, $variantes, $local, $enLocal);

            if ($comun !== null) {
                $this->publicarCarta->enTodos();
            } else {
                $this->publicarCarta->enLocal($local->id);
            }

            return $producto->unsetRelations();
        });
    }

    /**
     * Para guardar muchos productos y avisar una sola vez a las tabletas. Quien llama
     * abre la transacción y publica al final.
     *
     * @param  array<string, mixed>|null  $comun
     * @param  list<DatosVariante>  $variantes
     * @param  array{estacion_id: ?int, disponible: bool}  $enLocal
     */
    public function sinPublicar(Producto $producto, ?array $comun, array $variantes, Local $local, array $enLocal): void
    {
        if ($comun !== null) {
            $this->guardarComun($producto, $comun);
        }

        foreach ($variantes as $orden => $datos) {
            $variante = $this->variante($producto, $datos, $orden, puedeEditar: $comun !== null);

            if ($variante !== null) {
                $this->guardarPrecios($variante, $local, $datos['precios']);
            }
        }

        ProductoLocal::updateOrCreate(
            ['local_id' => $local->id, 'producto_id' => $producto->id],
            ['estacion_id' => $producto->esCombo() ? null : $enLocal['estacion_id'], 'disponible' => $enLocal['disponible']],
        );
    }

    /**
     * @param  array<string, mixed>  $comun
     */
    private function guardarComun(Producto $producto, array $comun): void
    {
        $producto->fill([
            'categoria_id' => $comun['categoria_id'],
            'nombre' => $comun['nombre'],
            'nombre_corto' => $comun['nombre_corto'],
            'descripcion' => $comun['descripcion'],
            'foto' => $comun['foto'],
            'activo' => $comun['activo'],
        ]);

        // El tipo no cambia después de creado: los pedidos dependen de él.
        if (! $producto->exists) {
            $producto->tipo = $comun['tipo'];
        }

        $producto->save();

        $producto->sinonimos()->delete();
        $producto->sinonimos()->createMany(array_map(fn (string $texto): array => ['texto' => $texto], $comun['sinonimos']));

        $this->guardarGrupos($producto, $producto->esCombo() ? [] : $comun['grupos']);

        $producto->componentes()->delete();
        $producto->componentes()->createMany($producto->esCombo() ? $comun['componentes'] : []);
    }

    /**
     * @param  DatosVariante  $datos
     */
    private function variante(Producto $producto, array $datos, int $orden, bool $puedeEditar): ?Variante
    {
        // Se busca dentro del producto: un id de otro producto se ignora.
        $variante = $datos['id'] === null ? null : $producto->variantes()->find($datos['id']);

        if (! $puedeEditar) {
            return $variante;
        }

        $variante ??= $producto->variantes()->make();
        $variante->fill(['nombre' => $datos['nombre'], 'activo' => $datos['activo'], 'orden' => $orden])->save();

        return $variante;
    }

    /**
     * @param  array<string, ?string>  $precios  Por canal; nulo deja de vender por ese canal
     */
    private function guardarPrecios(Variante $variante, Local $local, array $precios): void
    {
        $actuales = $variante->precios()->where('local_id', $local->id)->get()->keyBy(fn (Precio $precio): string => $precio->canal->value);

        foreach (CanalVenta::cases() as $canal) {
            $precio = $actuales->get($canal->value);
            $antes = $precio?->precio;
            $nuevo = $precios[$canal->value] ?? null;

            if ($antes === $nuevo || ($antes !== null && $nuevo !== null && bccomp($antes, $nuevo, 2) === 0)) {
                continue;
            }

            if ($nuevo === null) {
                $precio->delete();
            } else {
                Precio::updateOrCreate(
                    ['local_id' => $local->id, 'variante_id' => $variante->id, 'canal' => $canal],
                    ['precio' => $nuevo],
                );
            }

            Auditoria::registrar(
                'precio.cambiado',
                $variante,
                $antes === null ? null : ['canal' => $canal->value, 'precio' => $antes],
                $nuevo === null ? null : ['canal' => $canal->value, 'precio' => bcadd($nuevo, '0', 2)],
                $local->id,
            );
        }
    }

    /**
     * @param  list<DatosGrupo>  $grupos
     */
    private function guardarGrupos(Producto $producto, array $grupos): void
    {
        $conservados = [];

        foreach ($grupos as $orden => $datos) {
            $grupo = ($datos['id'] === null ? null : $producto->grupos()->find($datos['id'])) ?? $producto->grupos()->make();
            $grupo->fill([
                'nombre' => $datos['nombre'],
                'minimo' => $datos['minimo'],
                'maximo' => $datos['maximo'],
                'orden' => $orden,
            ])->save();

            $this->guardarOpciones($grupo, $datos['opciones']);
            $conservados[] = $grupo->id;
        }

        $producto->grupos()->whereKeyNot($conservados)->delete();
    }

    /**
     * @param  list<array{id: ?int, nombre: string, costo_extra: string}>  $opciones
     */
    private function guardarOpciones(GrupoOpciones $grupo, array $opciones): void
    {
        $conservadas = [];

        foreach ($opciones as $orden => $datos) {
            $opcion = ($datos['id'] === null ? null : $grupo->opciones()->find($datos['id'])) ?? $grupo->opciones()->make();
            $antes = $opcion->costo_extra;
            $opcion->fill(['nombre' => $datos['nombre'], 'costo_extra' => $datos['costo_extra'], 'orden' => $orden])->save();
            $conservadas[] = $opcion->id;

            if ($antes !== null && bccomp($antes, $opcion->costo_extra, 2) !== 0) {
                Auditoria::registrar('opcion.costo_cambiado', $opcion, ['costo_extra' => $antes], ['costo_extra' => $opcion->costo_extra]);
            }
        }

        $grupo->opciones()->whereKeyNot($conservadas)->delete();
    }
}
