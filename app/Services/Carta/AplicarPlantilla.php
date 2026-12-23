<?php

namespace App\Services\Carta;

use App\Enums\Rubro;
use App\Enums\TipoEstacion;
use App\Enums\TipoProducto;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Producto;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\DB;

/**
 * Carga una carta inicial según el rubro. Los productos quedan sin precio: no se venden
 * hasta que el dueño los ponga.
 */
class AplicarPlantilla
{
    public function __construct(private GuardarProducto $guardar, private PublicarCarta $publicar, private EmpresaActual $empresa) {}

    /**
     * @return int Productos creados; cero si la empresa ya tiene carta
     */
    public function handle(Rubro $rubro, Local $local): int
    {
        return DB::transaction(function () use ($rubro, $local): int {
            // Un doble toque no debe cargar la plantilla dos veces.
            Empresa::whereKey($this->empresa->idObligatorio())->lockForUpdate()->first();

            if (Categoria::exists()) {
                return 0;
            }

            $creados = 0;
            $orden = 0;

            foreach (self::datos($rubro) as $categoriaNombre => $productos) {
                $categoria = Categoria::create(['nombre' => $categoriaNombre, 'orden' => $orden++]);

                foreach ($productos as $producto) {
                    $this->crear($producto, $categoria, $local);
                    $creados++;
                }
            }

            $this->publicar->enTodos();

            return $creados;
        });
    }

    /**
     * @return array<string, list<array{nombre: string, estacion: string, presentaciones?: list<string>, sinonimos?: list<string>, grupos?: list<array{string, int, int, list<string>}>}>>
     */
    public static function datos(Rubro $rubro): array
    {
        return require database_path("seeders/Plantillas/{$rubro->value}.php");
    }

    /**
     * @param  array<string, mixed>  $producto
     */
    private function crear(array $producto, Categoria $categoria, Local $local): void
    {
        $tipo = TipoEstacion::from($producto['estacion']);
        $estacion = Estacion::where('local_id', $local->id)->where('tipo', $tipo)->where('activo', true)->orderBy('id')->first()
            ?? Estacion::firstOrCreate(['local_id' => $local->id, 'nombre' => $tipo->etiqueta()], ['tipo' => $tipo]);

        $this->guardar->sinPublicar(new Producto, [
            'categoria_id' => $categoria->id,
            'tipo' => TipoProducto::Simple,
            'nombre' => $producto['nombre'],
            'nombre_corto' => null,
            'descripcion' => null,
            'foto' => null,
            'activo' => true,
            'sinonimos' => $producto['sinonimos'] ?? [],
            'componentes' => [],
            'grupos' => array_map(fn (array $grupo): array => [
                'id' => null,
                'nombre' => $grupo[0],
                'minimo' => $grupo[1],
                'maximo' => $grupo[2],
                'opciones' => array_map(fn (string $opcion): array => ['id' => null, 'nombre' => $opcion, 'costo_extra' => '0.00'], $grupo[3]),
            ], $producto['grupos'] ?? []),
        ], array_map(
            fn (string $nombre): array => ['id' => null, 'nombre' => $nombre, 'activo' => true, 'precios' => []],
            $producto['presentaciones'] ?? ['Único'],
        ), $local, ['estacion_id' => $estacion->id, 'disponible' => true]);
    }
}
