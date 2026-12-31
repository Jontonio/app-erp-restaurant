<?php

namespace App\Http\Controllers\AppMovil;

use App\Enums\MedioPago;
use App\Exceptions\ErrorDeApp;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SesionDeApp;
use App\Http\Requests\CrearVentaDeAppRequest;
use App\Models\Auditoria;
use App\Models\VentaApp;
use App\Services\Acceso\AutorizacionPorPin;
use App\Services\AppMovil\DocumentosDeApp;
use App\Services\AppMovil\VentasDeApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Cotiza, cobra, reimprime y anula las ventas de la app móvil.
 */
class VentasController extends Controller
{
    public function __construct(private VentasDeApp $ventas, private DocumentosDeApp $documentos) {}

    public function cotizar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'tipo_atencion' => ['nullable', Rule::in(['aqui', 'llevar'])],
            ...CrearVentaDeAppRequest::reglasDeItems(),
        ]);

        return response()->json($this->ventas->cotizar($request->attributes->get(SesionDeApp::LOCAL), $datos['tipo_atencion'] ?? 'aqui', $datos['items']));
    }

    public function crear(CrearVentaDeAppRequest $request): JsonResponse
    {
        return $this->responder($this->ventas->crear($request->attributes->get(SesionDeApp::LOCAL), $request->user(), $this->clave($request), $request->validated()));
    }

    public function pagar(Request $request, int $venta): JsonResponse
    {
        $pago = $request->validate([
            'medio' => ['required', Rule::enum(MedioPago::class)],
            'monto_centimos' => ['required', 'integer', 'min:1', 'max:100000000'],
            'recibido_centimos' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'numero_operacion' => ['nullable', 'string', 'max:40'],
        ]);

        return $this->responder($this->ventas->pagar($this->venta($request, $venta), $request->user(), $this->clave($request), $pago));
    }

    public function ver(Request $request, int $venta): JsonResponse
    {
        return $this->responder($this->venta($request, $venta));
    }

    public function impresion(Request $request, int $venta): JsonResponse
    {
        return response()->json($this->documentos->impresion($this->venta($request, $venta)));
    }

    /**
     * Deja constancia de cada papel, para saber quién sacó copias.
     */
    public function impresa(Request $request, int $venta): JsonResponse
    {
        $datos = $request->validate(['exito' => ['required', 'boolean'], 'copia' => ['required', 'boolean']]);
        $venta = $this->venta($request, $venta);

        if ($venta->venta !== null) {
            Auditoria::registrar($datos['copia'] ? 'venta.copia_impresa' : 'venta.impresa', $venta->venta, null, ['exito' => (bool) $datos['exito']], $venta->local_id);
        }

        return response()->json(['recibido' => true]);
    }

    public function anular(Request $request, int $venta, AutorizacionPorPin $autorizacion): JsonResponse
    {
        $datos = $request->validate([
            'autoriza_id' => ['required', 'integer'],
            'pin' => ['required', 'string', 'regex:/^\d{4}$/'],
            'motivo' => ['required', 'string', 'min:3', 'max:120'],
        ]);

        try {
            $autoriza = $autorizacion->verificar($request->attributes->get(SesionDeApp::LOCAL), (int) $datos['autoriza_id'], $datos['pin']);
        } catch (ValidationException $e) {
            // 422 y no 401: el PIN está mal, pero la sesión de quien lo escribe sigue siendo válida.
            throw new ErrorDeApp(422, 'pin_incorrecto', $e->getMessage());
        }

        return $this->responder($this->ventas->anular($this->venta($request, $venta), $datos['motivo'], $request->user(), $autoriza));
    }

    private function venta(Request $request, int $id): VentaApp
    {
        return VentaApp::where('local_id', $request->attributes->get(SesionDeApp::LOCAL)->id)->findOrFail($id);
    }

    private function responder(VentaApp $venta): JsonResponse
    {
        return response()->json($this->documentos->resumen($venta));
    }

    private function clave(Request $request): string
    {
        return Validator::make(['clave' => $request->header('Idempotency-Key')], ['clave' => ['required', 'uuid']])->validate()['clave'];
    }
}
