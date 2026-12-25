<?php

use App\Http\Controllers\Impresion\TrabajosController;
use App\Http\Middleware\ProgramaDeImpresion;
use Illuminate\Support\Facades\Route;

/*
| Programa de impresión de la PC de cada local. No usa sesión: se identifica con la
| clave del local.
*/
Route::middleware(ProgramaDeImpresion::class)->prefix('impresion')->name('impresion.')->group(function () {
    Route::post('/trabajos', [TrabajosController::class, 'tomar'])->name('tomar');
    Route::post('/trabajos/{trabajo}', [TrabajosController::class, 'resultado'])->whereNumber('trabajo')->name('resultado');
});
