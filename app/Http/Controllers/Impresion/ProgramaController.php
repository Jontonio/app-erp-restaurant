<?php

namespace App\Http\Controllers\Impresion;

use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Descarga del programa que imprime desde la PC del local. No lleva la clave.
 */
class ProgramaController extends Controller
{
    public function __invoke(): BinaryFileResponse
    {
        return response()->download(resource_path('impresion/impresion-erp.ps1'), headers: ['Content-Type' => 'application/octet-stream']);
    }
}
