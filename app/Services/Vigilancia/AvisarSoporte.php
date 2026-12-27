<?php

namespace App\Services\Vigilancia;

use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Escribe a soporte en el momento, sin pasar por la cola: puede ser justo lo detenido.
 */
class AvisarSoporte
{
    public function handle(string $asunto, string $texto): void
    {
        $correo = config('vigilancia.correo');

        if (blank($correo)) {
            return;
        }

        try {
            Mail::raw("{$texto}\n\nServidor: ".config('app.url'), fn ($mensaje) => $mensaje->to($correo)->subject($asunto));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
