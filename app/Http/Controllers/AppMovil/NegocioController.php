<?php

namespace App\Http\Controllers\AppMovil;

use App\Enums\DocumentoIdentidad;
use App\Exceptions\ErrorDeApp;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SesionDeApp;
use App\Models\Comprobante;
use App\Models\ConfiguracionApp;
use App\Models\Empresa;
use App\Models\FraseNoEntendida;
use App\Models\Producto;
use App\Models\Scopes\EmpresaScope;
use App\Services\AppMovil\CartaDeApp;
use App\Services\AppMovil\ComprobantesDeApp;
use App\Services\AppMovil\ConsultaDocumentos;
use App\Services\Facturacion\TasaVigente;
use App\Support\EmpresaActual;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Datos del negocio que la app móvil consulta: configuración, carta, fotos y clientes.
 */
class NegocioController extends Controller
{
    public function configuracion(Request $request, TasaVigente $tasas, ComprobantesDeApp $comprobantes): JsonResponse
    {
        $ajustes = ConfiguracionApp::actual();
        $servidor = $request->getSchemeAndHttpHost().$request->getBaseUrl();

        return response()->json([
            'negocio' => $ajustes->negocio($request->user()->empresa, $servidor),
            'tasas' => $tasas->desde(now()) ?: [['tasa_pb' => 0, 'desde' => '2000-01-01', 'hasta' => null]],
            'medios_pago' => $ajustes->mediosDePago($servidor),
            'comprobantes' => $comprobantes->permitidos($ajustes),
            'opciones' => $ajustes->only(['atenciones', 'dictado', 'pedir_nombre', 'sugerir_bebidas']),
        ]);
    }

    /**
     * Con ETag: mientras la carta no cambie, la app conserva su copia y no la descarga otra vez.
     */
    public function carta(Request $request, CartaDeApp $carta): Response
    {
        $respuesta = response(json_encode($carta->obtener($request->attributes->get(SesionDeApp::LOCAL), $request->getSchemeAndHttpHost().$request->getBaseUrl()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            ->header('Content-Type', 'application/json');
        $respuesta->setEtag(sha1($respuesta->getContent()));
        $respuesta->isNotModified($request);

        return $respuesta;
    }

    /**
     * No pide sesión: la dirección va firmada y solo la recibe un equipo vinculado con su carta.
     */
    public function foto(int $producto, EmpresaActual $empresaActual): StreamedResponse
    {
        $producto = Producto::withoutGlobalScope(EmpresaScope::class)->findOrFail($producto);
        $empresaActual->establecer($producto->empresa);

        return $this->archivo($producto->foto);
    }

    /**
     * Logo, portada o QR de cobro. Como la foto, va firmada: la app la pide antes de que alguien entre.
     */
    public function imagen(Empresa $empresa, string $campo, EmpresaActual $empresaActual): StreamedResponse
    {
        $empresaActual->establecer($empresa);

        return $this->archivo(ConfiguracionApp::actual()->{$campo});
    }

    /**
     * Último nombre y dirección con que se le emitió un comprobante a ese documento.
     */
    public function cliente(Request $request, ConsultaDocumentos $consulta): JsonResponse
    {
        $datos = $request->validate(['tipo' => ['required', Rule::in(['dni', 'ruc'])], 'numero' => ['required', $request->input('tipo') === 'ruc' ? 'digits:11' : 'digits:8']]);
        $comprobante = Comprobante::where('cliente_tipo', $datos['tipo'] === 'dni' ? DocumentoIdentidad::Dni : DocumentoIdentidad::Ruc)
            ->where('cliente_numero', $datos['numero'])
            ->latest('id')
            ->first(['cliente_numero', 'cliente_nombre', 'cliente_direccion']);

        if ($comprobante === null) {
            return response()->json($consulta->buscar($datos['tipo'], $datos['numero'])
                ?? throw new ErrorDeApp(404, 'no_encontrado', 'No se encontró ese documento.'));
        }

        return response()->json([
            'numero' => $comprobante->cliente_numero,
            'nombre' => $comprobante->cliente_nombre,
            'direccion' => $comprobante->cliente_direccion,
        ]);
    }

    public function frases(Request $request): JsonResponse
    {
        $datos = $request->validate(['frases' => ['required', 'array', 'max:20'], 'frases.*' => ['required', 'string', 'max:500']]);
        $local = $request->attributes->get(SesionDeApp::LOCAL);

        foreach ($datos['frases'] as $frase) {
            FraseNoEntendida::firstOrCreate(['local_id' => $local->id, 'texto' => Str::limit(Str::lower(trim($frase)), 117)], ['veces' => 0])->increment('veces');
        }

        return response()->json(['recibido' => true]);
    }

    private function archivo(?string $ruta): StreamedResponse
    {
        abort_if($ruta === null || ! Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta, headers: [
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
