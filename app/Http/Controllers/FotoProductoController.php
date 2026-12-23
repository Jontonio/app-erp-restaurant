<?php

namespace App\Http\Controllers;

use App\Models\Producto;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FotoProductoController extends Controller
{
    /**
     * Las fotos están en el disco privado: solo las ve la empresa dueña del producto.
     */
    public function __invoke(Producto $producto): StreamedResponse
    {
        abort_if($producto->foto === null || ! Storage::disk('local')->exists($producto->foto), 404);

        return Storage::disk('local')->response($producto->foto, headers: [
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
