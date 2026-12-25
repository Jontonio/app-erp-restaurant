<?php

namespace App\Http\Controllers;

use App\Models\Comprobante;
use App\Models\DatosFiscales;
use App\Models\Scopes\EmpresaScope;
use App\Services\Facturacion\CodigoQr;
use App\Support\EmpresaActual;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/**
 * PDF o XML de un comprobante para el cliente. No pide sesión: la dirección va firmada
 * y vence, así que solo la abre quien la recibió.
 */
class ComprobantePublicoController extends Controller
{
    public function __invoke(int $comprobante, string $formato, EmpresaActual $empresaActual, CodigoQr $qr): Response
    {
        $comprobante = Comprobante::withoutGlobalScope(EmpresaScope::class)->findOrFail($comprobante);

        return $empresaActual->ejecutarComo($comprobante->empresa, function () use ($comprobante, $formato, $qr): Response {
            $nombre = "{$comprobante->empresa->ruc}-{$comprobante->tipo_documento->codigoSunat()}-{$comprobante->codigo()}";
            $respuesta = $formato === 'xml'
                ? response($comprobante->xml, 200, ['Content-Type' => 'application/xml', 'Content-Disposition' => "attachment; filename=\"{$nombre}.xml\""])
                : Pdf::loadView('comprobante-pdf', [
                    'comprobante' => $comprobante->load('items', 'local'),
                    'domicilio' => DatosFiscales::actuales()->domicilio(),
                    'qr' => $qr->imagen($comprobante),
                ])->setPaper('a4')->stream("{$nombre}.pdf");

            $respuesta->headers->set('X-Robots-Tag', 'noindex');

            return $respuesta;
        });
    }
}
