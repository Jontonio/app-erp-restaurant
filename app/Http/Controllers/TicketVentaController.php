<?php

namespace App\Http\Controllers;

use App\Models\DatosFiscales;
use App\Models\Local;
use App\Models\Venta;
use App\Services\Acceso\LocalesDeTrabajo;
use App\Services\Facturacion\CodigoQr;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Ticket de 80 mm de una venta, con su boleta o factura si ya la tiene, para imprimir desde el navegador en un local
 * sin ticketera configurada. Con ticketera sale solo, por App\Services\Impresion\ColaImpresion.
 */
class TicketVentaController extends Controller
{
    public function __invoke(Request $request, Venta $venta, LocalesDeTrabajo $locales, CodigoQr $qr): View
    {
        abort_unless($locales->de($request->user())->contains('id', $venta->local_id), 403);

        $venta->load('items', 'pagos', 'user', 'pedido.mesas', 'pedido.mesa', 'empresa', 'comprobante');

        return view('ticket-venta', [
            'venta' => $venta,
            'local' => Local::findOrFail($venta->local_id),
            'comprobante' => $venta->comprobante,
            'domicilio' => $venta->comprobante === null ? null : DatosFiscales::actuales()->domicilio(),
            'qr' => $venta->comprobante === null ? null : $qr->imagen($venta->comprobante),
        ]);
    }
}
