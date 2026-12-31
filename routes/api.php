<?php

use App\Enums\Permiso;
use App\Http\Controllers\AppMovil\AccesoController;
use App\Http\Controllers\AppMovil\CajaController;
use App\Http\Controllers\AppMovil\NegocioController;
use App\Http\Controllers\AppMovil\VentasController;
use App\Http\Controllers\EstadoController;
use App\Http\Controllers\Impresion\TrabajosController;
use App\Http\Middleware\EquipoDeApp;
use App\Http\Middleware\ProgramaDeImpresion;
use App\Http\Middleware\SesionDeApp;
use App\Models\ConfiguracionApp;
use Illuminate\Support\Facades\Route;

// Para un monitor externo: 200 si las tareas y la cola funcionan, 503 si no.
Route::get('/estado', EstadoController::class)->middleware('throttle:60,1')->name('estado');

/*
| Programa de impresión de la PC de cada local. No usa sesión: se identifica con la
| clave del local.
*/
Route::middleware(ProgramaDeImpresion::class)->prefix('impresion')->name('impresion.')->group(function () {
    Route::post('/trabajos', [TrabajosController::class, 'tomar'])->name('tomar');
    Route::post('/trabajos/{trabajo}', [TrabajosController::class, 'resultado'])->whereNumber('trabajo')->name('resultado');
});

/*
| App Android de pedido y cobro. No usa cookies: el equipo se identifica con el token que recibe
| al vincularse, y cada persona, con el que recibe al poner su PIN.
*/
Route::prefix('v1')->name('app.')->group(function () {
    Route::post('/equipos/vincular', [AccesoController::class, 'vincular'])->middleware('throttle:20,1')->name('vincular');
    Route::get('/fotos/{producto}', [NegocioController::class, 'foto'])->whereNumber('producto')->middleware('signed:relative')->name('foto');
    Route::get('/imagenes/{empresa}/{campo}', [NegocioController::class, 'imagen'])->whereNumber('empresa')->whereIn('campo', ConfiguracionApp::IMAGENES)->middleware('signed:relative')->name('imagen');

    Route::middleware(EquipoDeApp::class)->group(function () {
        Route::get('/equipo/personal', [AccesoController::class, 'personal'])->name('personal');
        Route::post('/sesion/pin', [AccesoController::class, 'entrar'])->middleware('throttle:30,1')->name('entrar');
    });

    Route::middleware(SesionDeApp::class)->group(function () {
        Route::get('/configuracion', [NegocioController::class, 'configuracion'])->name('configuracion');
        Route::get('/carta', [NegocioController::class, 'carta'])->name('carta');
        Route::post('/voz/no-entendido', [NegocioController::class, 'frases'])->name('frases');
        Route::get('/autorizadores', [AccesoController::class, 'autorizadores'])->name('autorizadores');
        Route::get('/caja/actual', [CajaController::class, 'actual'])->name('caja');
        Route::post('/ventas/cotizar', [VentasController::class, 'cotizar'])->name('cotizar');

        Route::middleware('can:'.Permiso::OperarCaja->value)->group(function () {
            Route::get('/clientes/consulta', [NegocioController::class, 'cliente'])->middleware('throttle:30,1')->name('cliente');
            Route::post('/caja/abrir', [CajaController::class, 'abrir'])->name('caja.abrir');
            Route::post('/caja/cerrar', [CajaController::class, 'cerrar'])->name('caja.cerrar');

            Route::post('/ventas', [VentasController::class, 'crear'])->name('ventas.crear');
            Route::prefix('ventas/{venta}')->whereNumber('venta')->name('ventas.')->group(function () {
                Route::get('/', [VentasController::class, 'ver'])->name('ver');
                Route::post('/pagos', [VentasController::class, 'pagar'])->name('pagar');
                Route::get('/impresion', [VentasController::class, 'impresion'])->name('impresion');
                Route::post('/impresiones', [VentasController::class, 'impresa'])->name('impresa');
                Route::post('/anular', [VentasController::class, 'anular'])->name('anular');
            });
        });
    });
});
