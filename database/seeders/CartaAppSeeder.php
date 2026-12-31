<?php

namespace Database\Seeders;

use App\Enums\TipoEstacion;
use App\Enums\TipoProducto;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Producto;
use App\Models\Variante;
use App\Services\Carta\GuardarProducto;
use App\Services\Carta\PublicarCarta;
use App\Support\EmpresaActual;
use Illuminate\Database\Seeder;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * La carta con fotos que la app móvil traía de muestra, para la pollería demo. Precios de prueba.
 * Se carga una sola vez: php artisan db:seed --class=CartaAppSeeder
 */
class CartaAppSeeder extends Seeder
{
    private const PARTE = ['¿Qué parte?', ['Parte pierna', 'Parte pecho']];

    private const PRESA = ['¿Qué presa?', ['Pierna', 'Encuentro', 'Pecho', 'Ala']];

    private const GUARNICION = 'Papas, ensalada y cremas';

    /** Los productos de CartaDemoSeeder que esta carta reemplaza. Se desactivan: hay pedidos que los usan. */
    private const REEMPLAZADOS = ['Pollo a la brasa', 'Gaseosa personal'];

    /** Categoría, nombre, precio, foto, descripción, sinónimos y grupo de opciones. */
    private const PLATOS = [
        ['Pollos a la brasa', 'Pollo entero con papas', '78.00', 'entero', 'Papas familiares, ensalada y cremas. Para 4', ['pollo entero', 'entero'], null],
        ['Pollos a la brasa', '1/2 pollo con papas', '42.00', 'medio', self::GUARNICION, ['medio pollo', 'medio'], null],
        ['Pollos a la brasa', '1/4 de pollo con papas', '25.00', 'parte_pecho', self::GUARNICION, ['cuarto de pollo', 'cuarto'], self::PARTE],
        ['Pollos a la brasa', '1/8 de pollo con papas', '15.00', 'encuentro', self::GUARNICION, ['octavo de pollo', 'octavo'], self::PRESA],
        ['Mostritos y chaufa', 'Mostrito', '20.00', 'chaufa_especial', '1/8 de pollo, arroz chaufa y papas', [], self::PRESA],
        ['Mostritos y chaufa', 'Mostro', '30.00', 'chaufa_especial', '1/4 de pollo, arroz chaufa y papas', [], self::PARTE],
        ['Mostritos y chaufa', 'Arroz chaufa de pollo', '18.00', 'chaufa', null, ['chaufa', 'chaufa de pollo'], null],
        ['Parrilla y alitas', 'Anticuchos', '22.00', 'anticuchos', '2 palitos de corazón, choclo y ají', ['anticucho', 'porción de anticuchos'], null],
        ['Parrilla y alitas', 'Alitas BBQ', '24.00', 'alitas', '6 unidades con papas', ['alitas', 'porción de alitas'], null],
        ['Guarniciones', 'Salchipapa', '14.00', 'salchipapa', 'Papas, salchicha y cremas', [], null],
        ['Guarniciones', 'Porción de papas', '10.00', 'papas', null, ['papas', 'papas fritas', 'papitas'], null],
        ['Guarniciones', 'Papas familiares', '18.00', 'papas_familiar', 'Para 4 personas', [], null],
        ['Guarniciones', 'Ensalada fresca', '8.00', 'ensalada', 'Lechuga, tomate y pepino', ['ensaladita'], null],
        ['Bebidas', 'Inca Kola personal', '4.00', 'inca_personal', null, ['inca', 'gaseosa', 'gaseosa amarilla'], null],
        ['Bebidas', 'Inca Kola 1 litro', '9.00', 'inca_litro', null, ['inca', 'gaseosa', 'inca kola de litro'], null],
        ['Bebidas', 'Inca Kola 1.5 litros', '12.00', 'inca_grande', null, ['inca', 'gaseosa'], null],
        ['Bebidas', 'Coca-Cola personal', '4.00', 'coca_personal', null, ['coca', 'gaseosa', 'gaseosa negra'], null],
        ['Bebidas', 'Coca-Cola 1 litro', '9.00', 'coca_litro', null, ['coca', 'gaseosa', 'coca cola de litro'], null],
        ['Bebidas', 'Chicha morada personal', '5.00', 'chicha', null, ['chicha'], null],
        ['Bebidas', 'Chicha morada 1 litro', '12.00', 'chicha_jarra', null, ['chicha', 'chicha de litro'], null],
        ['Bebidas', 'Maracuyá personal', '6.00', 'maracuya', null, ['maracuyá', 'jugo de maracuyá', 'refresco de maracuyá'], null],
        ['Bebidas', 'Cerveza Cusqueña', '10.00', 'cusquena', 'Solo mayores de 18 años', ['cerveza', 'cusqueña', 'chela'], null],
    ];

    /** Nombre, precio, foto, descripción y cantidad de cada plato que lo compone. */
    private const COMBOS = [
        ['Combo familiar', '92.00', 'combo_familiar', 'Pollo entero, papas, ensalada y gaseosa 1.5 L', ['Pollo entero con papas' => 1, 'Inca Kola 1.5 litros' => 1]],
        ['Combo dúo', '52.00', 'brasa_papas', '1/2 pollo, papas, ensalada y 2 gaseosas personales', ['1/2 pollo con papas' => 1, 'Inca Kola personal' => 2]],
        ['Combo personal', '29.00', 'cuarto', '1/4 de pollo, papas y chicha personal', ['1/4 de pollo con papas' => 1, 'Chicha morada personal' => 1]],
    ];

    /** En el orden en que se ven en la app. */
    private const CATEGORIAS = ['Pollos a la brasa', 'Combos', 'Mostritos y chaufa', 'Parrilla y alitas', 'Guarniciones', 'Bebidas'];

    public function run(): void
    {
        $empresa = Empresa::firstWhere('ruc', '20000000001');

        if ($empresa === null) {
            return;
        }

        app(EmpresaActual::class)->ejecutarComo($empresa, function (): void {
            if (Producto::where('nombre', '1/4 de pollo con papas')->exists()) {
                return;
            }

            DB::transaction(fn () => $this->cargar());
            app(PublicarCarta::class)->enTodos();
        });
    }

    private function cargar(): void
    {
        $local = Local::orderBy('id')->firstOrFail();
        $estaciones = Estacion::where('local_id', $local->id)->get()->keyBy(fn (Estacion $estacion): string => $estacion->tipo->value);
        $cocina = $estaciones[TipoEstacion::Cocina->value]->id;
        $porCategoria = [
            'Pollos a la brasa' => $estaciones->get(TipoEstacion::Horno->value)?->id ?? $cocina,
            'Bebidas' => $estaciones->get(TipoEstacion::Bar->value)?->id ?? $cocina,
        ];

        foreach (self::CATEGORIAS as $orden => $nombre) {
            Categoria::updateOrCreate(['nombre' => $nombre], ['orden' => $orden, 'activo' => true]);
        }

        Producto::whereIn('nombre', self::REEMPLAZADOS)->get()->each->update(['activo' => false]);

        foreach (self::PLATOS as [$categoria, $nombre, $precio, $foto, $descripcion, $sinonimos, $grupo]) {
            $this->guardar($local, $categoria, $nombre, $precio, $foto, [
                'descripcion' => $descripcion,
                'sinonimos' => $sinonimos,
                'grupos' => $grupo === null ? [] : [['id' => null, 'nombre' => $grupo[0], 'minimo' => 1, 'maximo' => 1, 'opciones' => array_map(
                    fn (string $opcion): array => ['id' => null, 'nombre' => $opcion, 'costo_extra' => '0.00'],
                    $grupo[1],
                )]],
            ], $porCategoria[$categoria] ?? $cocina);
        }

        foreach (self::COMBOS as [$nombre, $precio, $foto, $descripcion, $partes]) {
            $componentes = [];

            foreach ($partes as $parte => $cantidad) {
                $componentes[] = ['variante_id' => Variante::whereRelation('producto', 'nombre', $parte)->firstOrFail()->id, 'cantidad' => $cantidad];
            }

            $this->guardar($local, 'Combos', $nombre, $precio, $foto, [
                'tipo' => TipoProducto::Combo,
                'descripcion' => $descripcion,
                'componentes' => $componentes,
            ], null);
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function guardar(Local $local, string $categoria, string $nombre, string $precio, string $foto, array $extra, ?int $estacion): void
    {
        $producto = Producto::firstWhere('nombre', $nombre) ?? new Producto;

        app(GuardarProducto::class)->sinPublicar($producto, [
            'categoria_id' => Categoria::firstWhere('nombre', $categoria)->id,
            'tipo' => TipoProducto::Simple,
            'nombre' => $nombre,
            'nombre_corto' => null,
            'foto' => Storage::disk('local')->putFile(app(EmpresaActual::class)->rutaArchivo('productos'), new File(database_path("seeders/fotos/{$foto}.jpg"))),
            'activo' => true,
            'sinonimos' => [],
            'grupos' => [],
            'componentes' => [],
            ...$extra,
        ], [[
            'id' => $producto->exists ? $producto->variantes()->value('id') : null,
            'nombre' => 'Único',
            'activo' => true,
            'precios' => ['salon' => $precio, 'llevar' => $precio, 'delivery' => $precio],
        ]], $local, ['estacion_id' => $estacion, 'disponible' => true]);
    }
}
