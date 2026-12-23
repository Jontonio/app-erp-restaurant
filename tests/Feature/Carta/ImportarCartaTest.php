<?php

use App\Enums\Rol;
use App\Enums\Rubro;
use App\Events\CartaActualizada;
use App\Models\Auditoria;
use App\Models\Categoria;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Precio;
use App\Models\Producto;
use App\Models\User;
use App\Services\Carta\AplicarPlantilla;
use App\Services\Carta\CartaDelLocal;
use App\Services\Carta\FormatoCarta;
use App\Services\Carta\ImportarCarta;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel as Formato;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(fn () => $this->seed(RolSeeder::class));

/**
 * Excel con el encabezado del formato y las filas indicadas.
 *
 * @param  list<list<mixed>>  $filas
 */
function excelDeCarta(array $filas, ?array $columnas = null): string
{
    $libro = new Spreadsheet;
    $hoja = $libro->getActiveSheet();

    foreach ([$columnas ?? FormatoCarta::COLUMNAS, ...$filas] as $i => $fila) {
        foreach ($fila as $j => $valor) {
            if ($valor !== null) {
                $hoja->getCell([$j + 1, $i + 1])->setValueExplicit($valor, is_string($valor) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
            }
        }
    }

    $ruta = tempnam(sys_get_temp_dir(), 'carta').'.xlsx';
    (new Xlsx($libro))->save($ruta);

    return $ruta;
}

function localNuevo(): Local
{
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);

    return $local;
}

/**
 * @return array<string, array<string, mixed>>
 */
function cartaPublicada(Local $local): array
{
    return collect(app(CartaDelLocal::class)->obtener($local->refresh()))->flatMap(fn (array $categoria) => $categoria['productos'])->keyBy('nombre')->all();
}

it('carga desde Excel la carta de un local nuevo', function () {
    $local = localNuevo();
    $ruta = excelDeCarta([
        ['Pollos', 'Pollo a la brasa', '1/4', 'Horno', 18, 19.5, null, 'Pollo', 'brasa, pollito', 'Con papas'],
        ['Pollos', 'pollo a la  BRASA', 'Entero', null, 'S/ 62,90', null, null],
        [],
        ['Bebidas', 'Chicha', null, 'bar', 5],
    ]);

    $this->actingAs($dueno = User::factory()->conRol(Rol::Dueno, $local)->create());
    Livewire::actingAs($dueno)->test('pages::admin.importar')
        ->set('archivo', UploadedFile::fake()->createWithContent('carta.xlsx', file_get_contents($ruta)))
        ->assertHasNoErrors()
        ->assertSee(['Productos nuevos: 2', 'Horno, Bar'])
        ->call('importar')
        ->assertRedirect(route('admin.carta', ['local' => $local->id]));

    $carta = cartaPublicada($local);
    expect(array_keys($carta))->toBe(['Pollo a la brasa', 'Chicha'])
        ->and(array_column($carta['Pollo a la brasa']['variantes'], 'precios', 'nombre'))->toBe(['1/4' => ['salon' => '18.00', 'llevar' => '19.50'], 'Entero' => ['salon' => '62.90']])
        ->and($carta['Pollo a la brasa']['sinonimos'])->toBe(['brasa', 'pollito'])
        ->and($carta['Chicha']['variantes'][0]['nombre'])->toBe('Único')
        ->and(Estacion::orderBy('id')->pluck('nombre')->all())->toBe(['Horno', 'Bar'])
        ->and(Auditoria::where('accion', 'carta.importada')->sole()->user_id)->toBe($dueno->id);
});

it('actualiza solo lo que trae el archivo y conserva opciones, foto y demás precios', function () {
    $local = localNuevo();
    $producto = Producto::factory()->enVenta($local, '10.00')->create(['nombre' => 'Lomo', 'foto' => 'foto.webp', 'descripcion' => 'Con arroz']);
    $grupo = $producto->grupos()->create(['nombre' => 'Término', 'minimo' => 0, 'maximo' => 1]);
    $opcion = $grupo->opciones()->create(['nombre' => 'Medio', 'costo_extra' => '0.00']);
    $variante = $producto->variantes()->first();
    Precio::create(['local_id' => $local->id, 'variante_id' => $variante->id, 'canal' => 'llevar', 'precio' => '12.00']);
    $otro = Producto::factory()->enVenta($local, '7.00')->create(['nombre' => 'Sopa']);

    $lectura = app(ImportarCarta::class)->aplicar(excelDeCarta([[null, 'LOMO', 'único', null, 11.5]]), $local);

    $carta = cartaPublicada($local);
    expect($lectura['errores'])->toBe([])
        ->and($lectura['precios'])->toBe(['Lomo único · Salón: S/ 10.00 → S/ 11.50'])
        ->and($carta['Lomo']['variantes'])->toHaveCount(1)
        ->and($carta['Lomo']['variantes'][0]['precios'])->toBe(['salon' => '11.50', 'llevar' => '12.00'])
        ->and($carta['Lomo']['grupos'][0]['opciones'][0]['id'])->toBe($opcion->id)
        ->and($producto->refresh()->only(['foto', 'descripcion', 'nombre']))->toBe(['foto' => 'foto.webp', 'descripcion' => 'Con arroz', 'nombre' => 'Lomo'])
        ->and($carta)->toHaveKey($otro->nombre);
});

it('cambia el precio de un combo sin perder sus componentes', function () {
    $local = localNuevo();
    $pollo = Producto::factory()->enVenta($local)->create(['nombre' => 'Pollo']);
    Producto::factory()->comboDe($local, $pollo)->create(['nombre' => 'Combo']);

    app(ImportarCarta::class)->aplicar(excelDeCarta([[null, 'Combo', null, null, 33]]), $local);

    expect(cartaPublicada($local)['Combo'])
        ->variantes->{0}->precios->toBe(['salon' => '33.00'])
        ->componentes->toHaveCount(1);
});

it('explica el error con su fila y no guarda nada', function (array $fila, string $mensaje) {
    $local = localNuevo();

    $lectura = app(ImportarCarta::class)->aplicar(excelDeCarta([['Pollos', 'Bueno', null, 'Horno', 10], $fila]), $local);

    expect(implode(' ', $lectura['errores']))->toContain($mensaje)
        ->and(Producto::count())->toBe(0)
        ->and(Categoria::count())->toBe(0);
})->with([
    'precio con letras' => [['Pollos', 'Malo', null, 'Horno', 'diez'], 'Fila 3: el precio de Salón no es válido (diez)'],
    'precio cero' => [['Pollos', 'Malo', null, 'Horno', 0], 'Fila 3: el precio de Salón no es válido'],
    'tres decimales' => [['Pollos', 'Malo', null, 'Horno', 10.555], 'Fila 3: el precio de Salón no es válido'],
    'fórmula' => [['Pollos', 'Malo', null, 'Horno', '=1+1'], 'Fila 3: el precio de Salón no es válido'],
    '1/4 convertido en fecha' => [['Pollos', 'Malo', 46113, 'Horno', 10], 'Fila 3: Excel convirtió la presentación en una fecha'],
    'sin producto' => [['Pollos', null, null, 'Horno', 10], 'Fila 3: falta el producto'],
    'sin categoría' => [[null, 'Malo', null, 'Horno', 10], 'Malo: falta la categoría'],
    'sin estación' => [['Pollos', 'Malo', null, null, 10], 'Malo: falta la estación'],
    'estación desconocida' => [['Pollos', 'Malo', null, 'Azotea', 10], 'la estación “Azotea” no existe'],
    'presentación repetida' => [['Pollos', 'Bueno', null, 'Horno', 12], 'Fila 3: Bueno Único está repetido (también en la fila 2)'],
]);

it('rechaza un archivo que no es el formato', function () {
    $local = localNuevo();
    $roto = tempnam(sys_get_temp_dir(), 'carta').'.xlsx';
    file_put_contents($roto, 'no soy un Excel');

    expect(app(ImportarCarta::class)->analizar($roto, $local)['errores'][0])->toContain('No se pudo leer')
        ->and(app(ImportarCarta::class)->analizar(excelDeCarta([['a', 'b']], ['Uno', 'Dos']), $local)['errores'][0])->toContain('Faltan columnas');
});

it('descarga un formato que se puede volver a subir sin cambiar nada', function () {
    $local = localNuevo();
    Producto::factory()->enVenta($local, '18.90')->create(['nombre' => '=Pollo']);
    $producto = Producto::factory()->enVenta($local, '18.90')->create(['nombre' => 'Pollo']);
    $producto->variantes()->first()->update(['nombre' => '1/4']);
    $ruta = tempnam(sys_get_temp_dir(), 'carta').'.xlsx';
    file_put_contents($ruta, Excel::raw(new FormatoCarta($local), Formato::XLSX));

    $lectura = app(ImportarCarta::class)->analizar($ruta, $local);

    // Un nombre que empieza con "=" se escribe como texto y se rechaza al leer; el resto queda igual.
    expect($lectura['errores'])->toHaveCount(1)
        ->and($lectura['errores'][0])->toContain('tiene una fórmula')
        ->and($lectura)->existentes->toBe(1)->nuevos->toBe(0)->precios->toBe([]);
});

it('avisa a las tabletas una sola vez por local', function () {
    $local = localNuevo();
    Event::fake([CartaActualizada::class]);

    app(ImportarCarta::class)->aplicar(excelDeCarta([['A', 'Uno', null, 'Bar', 1], ['A', 'Dos', null, 'Bar', 2]]), $local);

    Event::assertDispatchedTimes(CartaActualizada::class, 1);
});

it('no usa ni cambia productos de otra empresa', function () {
    $ajeno = Local::factory()->create();
    $producto = Producto::factory()->enVenta($ajeno, '50.00')->create(['nombre' => 'Pollo']);
    $local = localNuevo();

    $lectura = app(ImportarCarta::class)->aplicar(excelDeCarta([['Pollos', 'Pollo', null, 'Horno', 10]]), $local);

    app(EmpresaActual::class)->establecer($ajeno->empresa);
    expect($lectura['nuevos'])->toBe(1)
        ->and($producto->variantes()->first()->precios()->sole()->precio)->toBe('50.00');
});

it('solo deja importar a quien edita la carta común', function (Rol $rol, int $estado) {
    $local = Local::factory()->create();
    Local::factory()->for($local->empresa)->create();

    $this->actingAs(User::factory()->conRol($rol, $local)->create())->get('/admin/importar')->assertStatus($estado);
})->with([[Rol::Dueno, 200], [Rol::Administrador, 403]]);

describe('plantillas por rubro', function () {
    it('carga la carta de ejemplo sin precios y no se repite', function (Rubro $rubro) {
        $local = localNuevo();
        $esperados = array_sum(array_map(count(...), AplicarPlantilla::datos($rubro)));

        expect(app(AplicarPlantilla::class)->handle($rubro, $local))->toBe($esperados)
            ->and(app(AplicarPlantilla::class)->handle($rubro, $local))->toBe(0)
            ->and(Producto::count())->toBe($esperados)
            ->and(Precio::count())->toBe(0)
            ->and(cartaPublicada($local))->toBe([]);
    })->with(Rubro::cases());

    it('queda en venta después de poner los precios en el Excel descargado', function () {
        $local = localNuevo();
        app(AplicarPlantilla::class)->handle(Rubro::Polleria, $local);
        $ruta = tempnam(sys_get_temp_dir(), 'carta').'.xlsx';
        file_put_contents($ruta, Excel::raw(new FormatoCarta($local), Formato::XLSX));
        $libro = IOFactory::load($ruta);
        $hoja = $libro->getActiveSheet();

        for ($fila = 2; $hoja->getCell("B{$fila}")->getValue() !== null; $fila++) {
            $hoja->setCellValue("E{$fila}", 10);
        }

        (new Xlsx($libro))->save($ruta);

        expect(app(ImportarCarta::class)->aplicar($ruta, $local)['errores'])->toBe([])
            ->and(cartaPublicada($local))->toHaveCount(Producto::count());
    });

    it('la ofrece al dueño cuando la carta está vacía', function () {
        $local = localNuevo();
        $local->empresa->update(['rubro' => Rubro::Chifa]);

        Livewire::actingAs(User::factory()->conRol(Rol::Dueno, $local)->create())->test('pages::admin.carta')
            ->assertSet('rubro', 'chifa')
            ->call('usarPlantilla')
            ->assertSee(['Chaufa de pollo', 'Sin precio'])
            ->assertDontSee('Empieza con una carta de ejemplo');
    });
});
