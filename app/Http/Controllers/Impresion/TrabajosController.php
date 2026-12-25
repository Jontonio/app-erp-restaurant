<?php

namespace App\Http\Controllers\Impresion;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ProgramaDeImpresion;
use App\Models\TrabajoImpresion;
use App\Services\Impresion\EntregaTrabajos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Cola de impresión para el programa de la PC del local.
 */
class TrabajosController extends Controller
{
    public function __construct(private EntregaTrabajos $entrega) {}

    public function tomar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'equipo' => ['required', 'uuid'],
            'omitir' => ['array', 'max:50'],
            'omitir.*' => ['integer'],
        ]);
        $trabajos = $this->entrega->tomar($request->attributes->get(ProgramaDeImpresion::LOCAL), $datos['equipo'], $datos['omitir'] ?? []);

        return response()->json(['trabajos' => $trabajos->map(fn (TrabajoImpresion $trabajo): array => [
            'id' => $trabajo->id,
            'impresora' => $trabajo->impresora_id,
            'titulo' => $trabajo->titulo,
            'conexion' => $trabajo->impresora->conexion->value,
            'destino' => $trabajo->impresora->destino,
            'contenido' => base64_encode($trabajo->contenido),
        ])->values()]);
    }

    public function resultado(Request $request, int $trabajo): Response
    {
        $datos = $request->validate([
            'equipo' => ['required', 'uuid'],
            'resultado' => ['required', Rule::in(['impreso', 'fallo', 'dudoso', 'espera'])],
            'error' => ['nullable', 'string', 'max:200'],
        ]);

        $this->entrega->resultado($request->attributes->get(ProgramaDeImpresion::LOCAL), $trabajo, $datos['equipo'], $datos['resultado'], $datos['error'] ?? null);

        return response()->noContent();
    }
}
