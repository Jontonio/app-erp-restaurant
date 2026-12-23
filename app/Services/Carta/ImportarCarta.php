<?php

namespace App\Services\Carta;

use App\Enums\CanalVenta;
use App\Enums\TipoEstacion;
use App\Enums\TipoProducto;
use App\Models\Auditoria;
use App\Models\Categoria;
use App\Models\ComboComponente;
use App\Models\Estacion;
use App\Models\GrupoOpciones;
use App\Models\Local;
use App\Models\Opcion;
use App\Models\Precio;
use App\Models\Producto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as Formato;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

/**
 * Carga la carta de un local desde Excel, una fila por presentación. Los productos se
 * reconocen por su nombre. Una celda vacía no cambia lo que ya había, y lo que no está
 * en el archivo queda igual.
 *
 * @phpstan-type Lectura array{errores: list<string>, productos: list<array<string, mixed>>, nuevos: int, existentes: int, sinPrecio: int, precios: list<string>, categorias: list<string>, estaciones: list<string>}
 */
class ImportarCarta
{
    private const OBLIGATORIAS = ['categoria', 'producto', 'presentacion', 'estacion', 'precio_salon'];

    /** Números de serie de Excel para fechas entre 2009 y 2064: "1/4" escrito en una celda común. */
    private const FECHAS = [40000, 60000];

    public function __construct(private GuardarProducto $guardar, private PublicarCarta $publicar) {}

    /**
     * Revisa el archivo sin guardar nada.
     *
     * @return Lectura
     */
    public function analizar(string $ruta, Local $local): array
    {
        $lectura = ['errores' => [], 'productos' => [], 'nuevos' => 0, 'existentes' => 0, 'sinPrecio' => 0, 'precios' => [], 'categorias' => [], 'estaciones' => []];

        try {
            $filas = Excel::toArray(new HojaCarta, $ruta, null, Formato::XLSX)[0] ?? [];
        } catch (Throwable) {
            $lectura['errores'][] = 'No se pudo leer el archivo. Guárdalo como libro de Excel (.xlsx).';

            return $lectura;
        }

        $faltan = array_diff(self::OBLIGATORIAS, array_keys($filas[0] ?? []));

        if ($faltan !== []) {
            $lectura['errores'][] = 'Faltan columnas o el archivo está vacío. Usa el formato que se descarga aquí, sin cambiar la primera fila.';

            return $lectura;
        }

        if (count(array_filter($filas, $this->conDatos(...))) > HojaCarta::MAXIMO_FILAS) {
            $lectura['errores'][] = 'El archivo pasa de '.HojaCarta::MAXIMO_FILAS.' filas. Divídelo en dos.';

            return $lectura;
        }

        $grupos = [];

        foreach ($filas as $indice => $fila) {
            if (! $this->conDatos($fila)) {
                continue;
            }

            $limpia = $this->limpiar($fila, $indice + 2, $lectura['errores']);

            if ($limpia !== null) {
                $grupos[self::clave($limpia['producto'])][] = $limpia;
            }
        }

        $existentes = $this->existentes($local);
        $categorias = Categoria::pluck('nombre')->mapWithKeys(fn (string $nombre): array => [self::clave($nombre) => $nombre])->all();
        $estaciones = Estacion::where('local_id', $local->id)->get()->keyBy(fn (Estacion $estacion): string => self::clave($estacion->nombre))->all();

        foreach ($grupos as $clave => $delProducto) {
            $this->preparar($delProducto, $existentes[$clave] ?? null, $categorias, $estaciones, $lectura);
        }

        if ($grupos === [] && $lectura['errores'] === []) {
            $lectura['errores'][] = 'El archivo no tiene productos.';
        }

        return $lectura;
    }

    /**
     * Vuelve a revisar el archivo y lo guarda completo, o nada si algo está mal.
     *
     * @return Lectura
     */
    public function aplicar(string $ruta, Local $local): array
    {
        return DB::transaction(function () use ($ruta, $local): array {
            // Dos importaciones a la vez no deben crear dos veces la misma categoría.
            Local::whereKey($local->id)->lockForUpdate()->first();
            $lectura = $this->analizar($ruta, $local);

            if ($lectura['errores'] !== []) {
                return $lectura;
            }

            $orden = (int) Categoria::max('orden');

            foreach ($lectura['categorias'] as $nombre) {
                Categoria::create(['nombre' => $nombre, 'orden' => ++$orden]);
            }

            foreach ($lectura['estaciones'] as $nombre) {
                Estacion::create(['local_id' => $local->id, 'nombre' => $nombre, 'tipo' => TipoEstacion::from(self::clave($nombre))]);
            }

            $categorias = Categoria::pluck('id', 'nombre')->mapWithKeys(fn (int $id, string $nombre): array => [self::clave($nombre) => $id]);
            $estaciones = Estacion::where('local_id', $local->id)->pluck('id', 'nombre')->mapWithKeys(fn (int $id, string $nombre): array => [self::clave($nombre) => $id]);

            foreach ($lectura['productos'] as $datos) {
                $this->guardar->sinPublicar(
                    $datos['id'] === null ? new Producto : Producto::findOrFail($datos['id']),
                    [...$datos['comun'], 'categoria_id' => $categorias[self::clave($datos['categoria'])]],
                    $datos['variantes'],
                    $local,
                    ['estacion_id' => $datos['estacion'] === null ? null : $estaciones[self::clave($datos['estacion'])], 'disponible' => $datos['disponible']],
                );
            }

            Auditoria::registrar('carta.importada', $local, null, [
                'nuevos' => $lectura['nuevos'],
                'existentes' => $lectura['existentes'],
                'precios' => count($lectura['precios']),
            ], $local->id);
            $this->publicar->enTodos();

            return $lectura;
        });
    }

    /**
     * Compara nombres como lo hace la base de datos: sin mayúsculas, tildes ni espacios dobles.
     */
    public static function clave(string $texto): string
    {
        return Str::lower(Str::ascii(Str::squish($texto)));
    }

    /**
     * @param  array<array-key, mixed>  $fila
     */
    private function conDatos(array $fila): bool
    {
        return array_any($fila, fn (mixed $valor): bool => trim((string) (is_scalar($valor) ? $valor : '')) !== '');
    }

    /**
     * @param  array<array-key, mixed>  $fila
     * @param  list<string>  $errores
     * @return array<string, mixed>|null
     */
    private function limpiar(array $fila, int $numero, array &$errores): ?array
    {
        $antes = count($errores);
        $limpia = ['fila' => $numero];
        $presentacion = $fila['presentacion'] ?? null;

        if (is_numeric($presentacion) && $presentacion >= self::FECHAS[0] && $presentacion <= self::FECHAS[1]) {
            $errores[] = "Fila {$numero}: Excel convirtió la presentación en una fecha. Escríbela con un apóstrofo delante, así: '1/4";
        }

        foreach (['categoria' => 60, 'producto' => 100, 'presentacion' => 40, 'estacion' => 40, 'nombre_corto' => 30, 'otros_nombres' => 500, 'descripcion' => 500] as $campo => $maximo) {
            $valor = $fila[$campo] ?? null;
            $texto = Str::squish(is_scalar($valor) ? (string) $valor : '');
            $nombre = str_replace(['categoria', 'presentacion', 'estacion', 'descripcion', '_'], ['categoría', 'presentación', 'estación', 'descripción', ' '], $campo);

            if (Str::length($texto) > $maximo) {
                $errores[] = "Fila {$numero}: “{$nombre}” pasa de {$maximo} letras.";
            } elseif (str_starts_with($texto, '=')) {
                $errores[] = "Fila {$numero}: “{$nombre}” tiene una fórmula. Pega solo el valor.";
            }

            $limpia[$campo] = $texto === '' ? null : $texto;
        }

        if ($limpia['producto'] === null) {
            $errores[] = "Fila {$numero}: falta el producto.";
        }

        foreach (CanalVenta::cases() as $canal) {
            $limpia['precios'][$canal->value] = $this->importe($fila["precio_{$canal->value}"] ?? null, $canal, $numero, $errores);
        }

        return count($errores) === $antes ? $limpia : null;
    }

    /**
     * Acepta 18, 18.5, "18,50" y "S/ 18.50".
     *
     * @param  list<string>  $errores
     */
    private function importe(mixed $valor, CanalVenta $canal, int $fila, array &$errores): ?string
    {
        // Excel guarda 18.90 como 18.899999...: se redondea solo ese ruido.
        $texto = is_float($valor) ? (string) round($valor, 6) : trim((string) (is_scalar($valor) ? $valor : ''));
        $texto = trim((string) preg_replace('/^s\/\.?\s*/i', '', $texto));

        if ($texto === '') {
            return null;
        }

        $texto = (string) preg_replace('/^(\d+),(\d{1,2})$/', '$1.$2', $texto);

        if (preg_match('/^\d{1,5}(\.\d{1,2})?$/', $texto) !== 1 || bccomp($texto, '0', 2) <= 0) {
            $errores[] = "Fila {$fila}: el precio de {$canal->etiqueta()} no es válido ({$texto}). Escribe un número como 18.50.";

            return null;
        }

        return bcadd($texto, '0', 2);
    }

    /**
     * @return array<string, Producto>
     */
    private function existentes(Local $local): array
    {
        $delLocal = fn ($query) => $query->where('local_id', $local->id);

        return Producto::with(['categoria', 'sinonimos', 'grupos.opciones', 'componentes', 'configuraciones' => $delLocal, 'configuraciones.estacion', 'variantes.precios' => $delLocal])
            ->get()
            ->keyBy(fn (Producto $producto): string => self::clave($producto->nombre))
            ->all();
    }

    /**
     * @param  non-empty-list<array<string, mixed>>  $filas
     * @param  array<string, string>  $categorias
     * @param  array<string, Estacion>  $estaciones
     * @param  Lectura  $lectura
     */
    private function preparar(array $filas, ?Producto $producto, array &$categorias, array $estaciones, array &$lectura): void
    {
        $nombre = $producto?->nombre ?? $filas[0]['producto'];
        $antes = count($lectura['errores']);
        $dato = function (string $campo) use ($filas, $nombre, &$lectura): ?string {
            $valores = array_values(array_filter(array_column($filas, $campo), fn (?string $valor): bool => $valor !== null));

            if (count(array_unique(array_map(self::clave(...), $valores))) > 1) {
                $lectura['errores'][] = "{$nombre}: sus filas tienen distinta “".str_replace(['categoria', 'estacion', '_'], ['categoría', 'estación', ' '], $campo).'”.';
            }

            return $valores[0] ?? null;
        };

        $categoria = $dato('categoria') ?? $producto?->categoria->nombre;
        $configuracion = $producto?->configuraciones->first();
        $esCombo = (bool) $producto?->esCombo();
        $estacion = $esCombo ? null : ($dato('estacion') ?? $configuracion?->estacion?->nombre);

        if ($categoria === null) {
            $lectura['errores'][] = "{$nombre}: falta la categoría.";
        } elseif (! isset($categorias[self::clave($categoria)])) {
            $categorias[self::clave($categoria)] = $categoria;
            $lectura['categorias'][] = $categoria;
        }

        if (! $esCombo) {
            $this->revisarEstacion($nombre, $estacion, $estaciones, $lectura);
        }

        $variantes = $this->variantes($nombre, $filas, $producto, $lectura);
        $sinonimos = $dato('otros_nombres');
        $sinonimos = $sinonimos === null
            ? ($producto?->sinonimos->pluck('texto')->all() ?? [])
            : array_values(collect(explode(',', $sinonimos))->map(fn (string $texto): string => Str::squish($texto))->filter()->unique(self::clave(...))->all());

        if (array_any($sinonimos, fn (string $texto): bool => Str::length($texto) > 60)) {
            $lectura['errores'][] = "{$nombre}: cada uno de los otros nombres puede tener hasta 60 letras. Sepáralos con comas.";
        }

        $cortoYDescripcion = ['nombre_corto' => $dato('nombre_corto') ?? $producto?->nombre_corto, 'descripcion' => $dato('descripcion') ?? $producto?->descripcion];

        if (count($lectura['errores']) !== $antes) {
            return;
        }

        $lectura[$producto === null ? 'nuevos' : 'existentes']++;
        $lectura['sinPrecio'] += array_any($variantes, fn (array $variante): bool => $variante['activo'] && array_filter($variante['precios']) !== []) ? 0 : 1;
        $lectura['productos'][] = [
            'id' => $producto?->id,
            'categoria' => $categoria,
            'estacion' => $estacion,
            'disponible' => $configuracion->disponible ?? true,
            'variantes' => $variantes,
            'comun' => [
                'tipo' => $producto?->tipo ?? TipoProducto::Simple,
                'nombre' => $nombre,
                ...$cortoYDescripcion,
                'foto' => $producto?->foto,
                'activo' => $producto?->activo ?? true,
                'sinonimos' => $sinonimos,
                'grupos' => $this->grupos($producto),
                'componentes' => $producto?->componentes->map(fn (ComboComponente $componente): array => $componente->only(['variante_id', 'cantidad']))->all() ?? [],
            ],
        ];
    }

    /**
     * @param  array<string, Estacion>  $estaciones
     * @param  Lectura  $lectura
     */
    private function revisarEstacion(string $nombre, ?string $estacion, array $estaciones, array &$lectura): void
    {
        if ($estacion === null) {
            $lectura['errores'][] = "{$nombre}: falta la estación que lo prepara.";

            return;
        }

        $clave = self::clave($estacion);
        $existente = $estaciones[$clave] ?? null;

        if ($existente !== null) {
            if (! $existente->activo) {
                $lectura['errores'][] = "{$nombre}: la estación {$existente->nombre} está desactivada.";
            }
        } elseif (TipoEstacion::tryFrom($clave) === null) {
            $lectura['errores'][] = "{$nombre}: la estación “{$estacion}” no existe en este local. Créala primero en Estaciones.";
        } elseif (! in_array($clave, array_map(self::clave(...), $lectura['estaciones']), true)) {
            $lectura['estaciones'][] = TipoEstacion::from($clave)->etiqueta();
        }
    }

    /**
     * Todas las presentaciones del producto: las que ya tenía, con los precios del
     * archivo encima, y las nuevas al final.
     *
     * @param  non-empty-list<array<string, mixed>>  $filas
     * @param  Lectura  $lectura
     * @return list<array{id: ?int, nombre: string, activo: bool, precios: array<string, ?string>}>
     */
    private function variantes(string $nombre, array $filas, ?Producto $producto, array &$lectura): array
    {
        $variantes = [];

        foreach ($producto->variantes ?? [] as $variante) {
            $variantes[self::clave($variante->nombre)] = [
                'id' => $variante->id,
                'nombre' => $variante->nombre,
                'activo' => $variante->activo,
                'precios' => $variante->precios->mapWithKeys(fn (Precio $precio): array => [$precio->canal->value => $precio->precio])->all(),
            ];
        }

        $vistas = [];

        foreach ($filas as $fila) {
            $presentacion = $fila['presentacion'] ?? 'Único';
            $clave = self::clave($presentacion);

            if (isset($vistas[$clave])) {
                $lectura['errores'][] = "Fila {$fila['fila']}: {$nombre} {$presentacion} está repetido (también en la fila {$vistas[$clave]}).";

                continue;
            }

            $vistas[$clave] = $fila['fila'];
            $variantes[$clave] ??= ['id' => null, 'nombre' => $presentacion, 'activo' => true, 'precios' => []];

            foreach ($fila['precios'] as $canal => $precio) {
                $actual = $variantes[$clave]['precios'][$canal] ?? null;

                if ($precio !== null && ($actual === null || bccomp($actual, $precio, 2) !== 0)) {
                    $variantes[$clave]['precios'][$canal] = $precio;

                    if ($producto !== null) {
                        $lectura['precios'][] = "{$nombre} {$presentacion} · ".CanalVenta::from($canal)->etiqueta().': '.($actual === null ? 'sin precio' : "S/ {$actual}")." → S/ {$precio}";
                    }
                }
            }
        }

        if (count($variantes) > 20) {
            $lectura['errores'][] = "{$nombre}: puede tener hasta 20 presentaciones.";
        }

        return array_values($variantes);
    }

    /**
     * El Excel no trae las opciones: se conservan las que tiene el producto.
     *
     * @return list<array<string, mixed>>
     */
    private function grupos(?Producto $producto): array
    {
        return $producto?->grupos->map(fn (GrupoOpciones $grupo): array => [
            ...$grupo->only(['id', 'nombre', 'minimo', 'maximo']),
            'opciones' => $grupo->opciones->map(fn (Opcion $opcion): array => $opcion->only(['id', 'nombre', 'costo_extra']))->all(),
        ])->all() ?? [];
    }
}
