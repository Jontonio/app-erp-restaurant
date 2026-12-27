<?php

namespace App\Http\Controllers;

use App\Services\Vigilancia\Latidos;
use Illuminate\Http\JsonResponse;

/**
 * Para un monitor externo. No es /up: las tabletas usan esa dirección para saber si hay
 * conexión, y una cola detenida no debe dejarlas "sin red".
 */
class EstadoController extends Controller
{
    public function __invoke(Latidos $latidos): JsonResponse
    {
        $bien = $latidos->vivo(Latidos::PROGRAMADOR) && $latidos->vivo(Latidos::COLA);

        return response()->json(['estado' => $bien ? 'bien' : 'falla'], $bien ? 200 : 503);
    }
}
