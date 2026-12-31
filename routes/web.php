<?php

use App\Enums\Permiso;
use App\Http\Controllers\ComprobantePublicoController;
use App\Http\Controllers\EnviarPedidoController;
use App\Http\Controllers\FotoProductoController;
use App\Http\Controllers\Impresion\ProgramaController;
use App\Http\Controllers\SalirController;
use App\Http\Controllers\TicketVentaController;
use Illuminate\Support\Facades\Route;

/*
| Las rutas que usan datos de cliente llevan siempre los middleware
| 'auth' y 'empresa'.
*/
Route::middleware(['auth', 'empresa'])->group(function () {
    Route::livewire('/', 'pages::inicio')->name('inicio');
    Route::livewire('/cuenta', 'pages::cuenta')->name('cuenta');
    Route::livewire('/guia', 'pages::guia')->name('guia');

    Route::livewire('/admin/usuarios', 'pages::admin.usuarios')
        ->middleware('can:'.Permiso::GestionarUsuarios->value)
        ->name('admin.usuarios');

    Route::livewire('/admin/dispositivos', 'pages::admin.dispositivos')
        ->middleware('can:'.Permiso::GestionarDispositivos->value)
        ->name('admin.dispositivos');

    Route::middleware('can:'.Permiso::GestionarDispositivos->value)->prefix('admin')->name('admin.')->group(function () {
        Route::livewire('/impresoras', 'pages::admin.impresoras')->name('impresoras');
        Route::livewire('/app-movil', 'pages::admin.app')->name('app');
        Route::get('/impresoras/programa', ProgramaController::class)->name('impresoras.programa');
    });

    Route::livewire('/admin/facturacion', 'pages::admin.facturacion')
        ->middleware('can:'.Permiso::ConfigurarFacturacion->value)
        ->name('admin.facturacion');

    Route::livewire('/mesas', 'pages::mesas')->middleware('can:'.Permiso::VerMesas->value)->name('mesas');

    Route::middleware('can:'.Permiso::VerMesas->value)->prefix('pedidos')->group(function () {
        Route::livewire('/', 'pages::pedidos')->name('pedidos');
        Route::livewire('/nuevo/{canal}', 'pages::pedido')
            ->whereIn('canal', ['llevar', 'delivery'])
            ->name('pedido.nuevo');
        Route::livewire('/{pedido}', 'pages::pedido')->whereNumber('pedido')->name('pedido');
        Route::post('/envios', EnviarPedidoController::class)->name('envios');
    });

    Route::livewire('/cocina', 'pages::cocina.index')->middleware('can:'.Permiso::VerCocina->value)->name('cocina');
    Route::livewire('/cocina/{estacion}', 'pages::cocina.estacion')
        ->whereNumber('estacion')
        ->middleware('can:'.Permiso::VerCocina->value)
        ->name('cocina.estacion');
    Route::livewire('/agotados', 'pages::agotados')->middleware('can:'.Permiso::MarcarAgotados->value)->name('agotados');
    Route::livewire('/stock', 'pages::stock')->middleware('can:'.Permiso::GestionarStock->value)->name('stock');
    Route::livewire('/insumos', 'pages::insumos')->middleware('can:'.Permiso::GestionarStock->value)->name('insumos');
    Route::livewire('/compras', 'pages::compras')->middleware('can:'.Permiso::GestionarStock->value)->name('compras');
    Route::livewire('/reportes', 'pages::reportes')->middleware('can:'.Permiso::VerReportes->value)->name('reportes');
    Route::livewire('/kardex', 'pages::kardex')->middleware('can:'.Permiso::GestionarStock->value)->name('kardex');
    Route::livewire('/recetas', 'pages::recetas')->middleware('can:'.Permiso::GestionarCarta->value)->name('recetas');
    Route::livewire('/proveedores', 'pages::proveedores')->middleware('can:'.Permiso::GestionarStock->value)->name('proveedores');
    Route::livewire('/caja', 'pages::caja')->middleware('can:'.Permiso::OperarCaja->value)->name('caja');
    Route::livewire('/caja/corregir', 'pages::corregir')->middleware('can:'.Permiso::OperarCaja->value)->name('caja.corregir');
    Route::get('/caja/ventas/{venta}/ticket', TicketVentaController::class)
        ->middleware('can:'.Permiso::OperarCaja->value)
        ->whereNumber('venta')
        ->name('venta.ticket');
    Route::livewire('/impresion', 'pages::impresion')->middleware('can:'.Permiso::OperarCaja->value)->name('impresion');
    Route::livewire('/sunat', 'pages::sunat')->middleware('can:'.Permiso::VerComprobantes->value)->name('sunat');
    Route::livewire('/comprobantes', 'pages::control')->middleware('can:'.Permiso::VerComprobantes->value)->name('control');
    Route::livewire('/cierre', 'pages::cierre')->middleware('can:'.Permiso::GestionarCajas->value)->name('cierre');
    Route::livewire('/piloto', 'pages::piloto')->middleware('can:'.Permiso::GestionarCajas->value)->name('piloto');

    Route::livewire('/admin/salones', 'pages::admin.salones')
        ->middleware('can:'.Permiso::GestionarSalones->value)
        ->name('admin.salones');

    Route::livewire('/carta', 'pages::carta')->middleware('can:'.Permiso::VerCarta->value)->name('carta');
    Route::get('/productos/{producto}/foto', FotoProductoController::class)->name('productos.foto');

    Route::middleware('can:'.Permiso::GestionarCarta->value)->prefix('admin')->name('admin.')->group(function () {
        Route::livewire('/carta', 'pages::admin.carta')->name('carta');
        Route::livewire('/carta/nuevo', 'pages::admin.producto')->name('producto.nuevo');
        Route::livewire('/carta/{producto}', 'pages::admin.producto')->whereNumber('producto')->name('producto');
        Route::livewire('/estaciones', 'pages::admin.estaciones')->name('estaciones');
        Route::livewire('/promociones', 'pages::admin.promociones')->name('promociones');
        Route::livewire('/importar', 'pages::admin.importar')->middleware('can:editar-carta-comun')->name('importar');
    });
});

// Para el cliente: la dirección firmada reemplaza a la sesión.
Route::get('/comprobantes/{comprobante}/{formato}', ComprobantePublicoController::class)
    ->whereNumber('comprobante')
    ->whereIn('formato', ['pdf', 'xml'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('comprobante.publico');

Route::middleware('guest')->group(function () {
    Route::livewire('/ingresar', 'pages::acceso.login')->name('login');
    Route::livewire('/pin', 'pages::acceso.pin')->middleware('dispositivo')->name('acceso.pin');
});

Route::post('/salir', [SalirController::class, 'empresa'])->middleware('auth')->name('salir');

/*
| Plataforma: superadministradores, con sesión separada de las empresas.
*/
Route::prefix('plataforma')->name('plataforma.')->group(function () {
    Route::livewire('/ingresar', 'pages::plataforma.login')->middleware('guest:plataforma')->name('login');

    Route::middleware('auth:plataforma')->group(function () {
        Route::livewire('/', 'pages::plataforma.empresas')->name('empresas');
        Route::livewire('/vigilancia', 'pages::plataforma.vigilancia')->name('vigilancia');
        Route::post('/salir', [SalirController::class, 'plataforma'])->name('salir');
    });
});
