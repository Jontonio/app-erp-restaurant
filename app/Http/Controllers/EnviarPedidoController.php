<?php

namespace App\Http\Controllers;

use App\Exceptions\PedidoRechazado;
use App\Http\Requests\EnviarPedidoRequest;
use App\Models\Pedido;
use App\Services\Acceso\LocalesDeTrabajo;
use App\Services\Pedidos\EnviarPedido;
use Illuminate\Http\JsonResponse;

/**
 * Recibe las comandas de la cola de la tableta (resources/js/cola-envios.js).
 *
 * La tableta reintenta sola los errores de red y de servidor. Una respuesta 4xx
 * significa que el pedido necesita que el mozo lo corrija.
 */
class EnviarPedidoController extends Controller
{
    public function __invoke(EnviarPedidoRequest $request, EnviarPedido $enviar, LocalesDeTrabajo $locales): JsonResponse
    {
        $datos = $request->validated();
        $localId = isset($datos['pedido_id']) ? Pedido::find($datos['pedido_id'])?->local_id : (int) $datos['local_id'];
        abort_unless($locales->de($request->user())->contains('id', $localId), 404, 'Ese pedido no existe en este local.');

        try {
            $envio = $enviar->handle($request->user(), $localId, $datos);
        } catch (PedidoRechazado $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'pedido_id' => $envio->pedido_id,
            'numero' => $envio->pedido->numero,
            'url' => route('pedido', $envio->pedido_id),
            'total' => $envio->items()->pluck('importe')->reduce(fn (string $suma, string $importe): string => bcadd($suma, $importe, 2), '0.00'),
        ]);
    }
}
