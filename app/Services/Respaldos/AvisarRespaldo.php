<?php

namespace App\Services\Respaldos;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Deja el problema en el registro y, si hay a quién, lo manda por correo en el momento:
 * la cola puede ser justo lo que está detenido.
 */
class AvisarRespaldo
{
    public function handle(string $problema): void
    {
        // Un error de la base trae la consulta entera: el detalle queda en el registro.
        $problema = Str::limit($problema, 300);
        Log::critical("Copias de seguridad: {$problema}");
        $correo = config('respaldos.correo');

        if (blank($correo)) {
            return;
        }

        try {
            Mail::raw(
                "{$problema}\n\nServidor: ".config('app.url')."\nRevísalo hoy: sin una copia reciente, una falla del servidor puede perder ventas y comprobantes.",
                fn ($mensaje) => $mensaje->to($correo)->subject('Problema con las copias de seguridad'),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
