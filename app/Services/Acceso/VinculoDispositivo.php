<?php

namespace App\Services\Acceso;

use App\Enums\EstadoEmpresa;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\Scopes\EmpresaScope;
use App\Models\User;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Vincula un equipo a un local mediante un token guardado en una cookie cifrada.
 */
class VinculoDispositivo
{
    public const COOKIE = 'dispositivo';

    /** Máximo que aceptan los navegadores; se renueva en cada ingreso. */
    private const MINUTOS_COOKIE = 60 * 24 * 400;

    public function __construct(private EmpresaActual $empresaActual) {}

    public function vincular(Local $local, string $nombre, User $autor): Dispositivo
    {
        $token = Str::random(64);

        $dispositivo = new Dispositivo(['local_id' => $local->id, 'nombre' => $nombre]);
        $dispositivo->token_hash = Dispositivo::hashDeToken($token);
        $dispositivo->vinculado_por = $autor->id;
        $dispositivo->save();

        $this->guardarCookie($token);

        return $dispositivo;
    }

    /**
     * Dispositivo de la petición, si sigue vinculado y su empresa y local están activos.
     */
    public function actual(): ?Dispositivo
    {
        $token = request()->cookie(self::COOKIE);

        if (! is_string($token) || $token === '') {
            return null;
        }

        // El dispositivo determina la empresa: aún no hay ninguna activa.
        $dispositivo = Dispositivo::withoutGlobalScope(EmpresaScope::class)
            ->vigente()
            ->where('token_hash', Dispositivo::hashDeToken($token))
            ->first();

        if ($dispositivo === null || $dispositivo->empresa->estado !== EstadoEmpresa::Activa) {
            return null;
        }

        $localActivo = $this->empresaActual->ejecutarComo(
            $dispositivo->empresa,
            fn (): bool => (bool) $dispositivo->local?->activo,
        );

        return $localActivo ? $dispositivo : null;
    }

    public function registrarAcceso(Dispositivo $dispositivo): void
    {
        $dispositivo->forceFill(['ultimo_acceso_at' => now()])->save();
        $this->guardarCookie((string) request()->cookie(self::COOKIE));
    }

    private function guardarCookie(string $token): void
    {
        Cookie::queue(self::COOKIE, $token, self::MINUTOS_COOKIE);
    }
}
