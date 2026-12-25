<?php

namespace App\Http\Controllers;

use App\Models\Local;
use App\Models\Venta;
use App\Services\Acceso\LocalesDeTrabajo;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Ticket de 80 mm de una nota de venta, para imprimir desde el navegador. La cola
 * de impresión directa llega cuando se conozca el modelo de impresora.
 */
class TicketVentaController extends Controller
{
    public function __invoke(Request $request, Venta $venta, LocalesDeTrabajo $locales): View
    {
        abort_unless($locales->de($request->user())->contains('id', $venta->local_id), 403);

        $venta->load('items', 'pagos', 'user', 'pedido.mesas', 'pedido.mesa', 'empresa');

        return view('ticket-venta', [
            'venta' => $venta,
            'local' => Local::findOrFail($venta->local_id),
        ]);
    }
}
