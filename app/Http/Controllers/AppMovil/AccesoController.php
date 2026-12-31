<?php

namespace App\Http\Controllers\AppMovil;

use App\Enums\Permiso;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EquipoDeApp;
use App\Http\Middleware\SesionDeApp;
use App\Models\ConfiguracionApp;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Acceso\AutorizacionPorPin;
use App\Services\AppMovil\AccesoDeApp;
use App\Support\EmpresaActual;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Vinculación del equipo e ingreso por PIN de la app móvil.
 */
class AccesoController extends Controller
{
    public function __construct(private AccesoDeApp $acceso) {}

    public function vincular(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'usuario' => ['required', 'string', 'max:255'],
            'clave' => ['required', 'string', 'max:255'],
            'nombre_equipo' => ['required', 'string', 'max:60'],
            'local_id' => ['nullable', 'integer'],
        ]);

        ['token' => $token, 'dispositivo' => $dispositivo] = $this->acceso->vincular($datos['usuario'], $datos['clave'], $datos['nombre_equipo'], $datos['local_id'] ?? null);
        $empresa = $dispositivo->empresa;

        return response()->json([
            'token_equipo' => $token,
            'negocio' => app(EmpresaActual::class)->ejecutarComo($empresa, fn (): array => $this->negocio($request, $empresa)),
        ]);
    }

    public function personal(Request $request): JsonResponse
    {
        $dispositivo = $request->attributes->get(EquipoDeApp::DISPOSITIVO);

        return response()->json([
            'personas' => $this->acceso->personal($dispositivo)->map(fn (User $user): array => $this->persona($user)),
            'negocio' => $this->negocio($request, $dispositivo->empresa),
        ]);
    }

    public function entrar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'persona_id' => ['required', 'integer'],
            'pin' => ['required', 'string', 'regex:/^\d{4}$/'],
        ]);
        ['token' => $token, 'user' => $user] = $this->acceso->entrar($request->attributes->get(EquipoDeApp::DISPOSITIVO), (int) $datos['persona_id'], $datos['pin']);

        return response()->json(['token' => $token, 'persona' => $this->persona($user)]);
    }

    /**
     * Quienes pueden autorizar una anulación con su PIN.
     */
    public function autorizadores(Request $request, AutorizacionPorPin $autorizacion): JsonResponse
    {
        return response()->json(['personas' => $autorizacion->autorizadores($request->attributes->get(SesionDeApp::LOCAL))
            ->map(fn (User $user): array => ['id' => (string) $user->id, 'nombre' => $user->name])]);
    }

    /**
     * @return array<string, ?string>
     */
    private function negocio(Request $request, Empresa $empresa): array
    {
        return ConfiguracionApp::actual()->negocio($empresa, $request->getSchemeAndHttpHost().$request->getBaseUrl());
    }

    /**
     * @return array{id: string, nombre: string, rol: string, puede_cobrar: bool}
     */
    private function persona(User $user): array
    {
        return [
            'id' => (string) $user->id,
            'nombre' => $user->name,
            'rol' => match ($user->rol()) {
                Rol::Dueno, Rol::Administrador => 'administrador',
                Rol::Cajero => 'cajero',
                default => 'tomador',
            },
            'puede_cobrar' => $user->can(Permiso::OperarCaja->value),
        ];
    }
}
