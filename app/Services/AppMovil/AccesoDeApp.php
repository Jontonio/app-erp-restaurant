<?php

namespace App\Services\AppMovil;

use App\Enums\EstadoEmpresa;
use App\Enums\Permiso;
use App\Enums\Rol;
use App\Exceptions\ErrorDeApp;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\Scopes\EmpresaScope;
use App\Models\SesionApp;
use App\Models\User;
use App\Services\Acceso\AccesoPorCorreo;
use App\Services\Acceso\LimiteIntentos;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Ingreso a la app móvil, sin cookies: el dueño o administrador vincula el equipo una vez con
 * su correo, y cada persona entra con su PIN. De cada token solo se guarda el hash.
 */
class AccesoDeApp
{
    /** Roles que toman pedidos, cobran o autorizan. */
    private const ROLES = [Rol::Cajero, Rol::Mozo, Rol::Administrador, Rol::Dueno];

    private const SEGUNDOS_BLOQUEO_CORREO = 60;

    private const SEGUNDOS_BLOQUEO_PIN = 300;

    private const HORAS_SESION = 16;

    public function __construct(
        private LimiteIntentos $limite,
        private AccesoPorCorreo $correo,
        private EmpresaActual $empresaActual,
    ) {}

    /**
     * @return array{token: string, dispositivo: Dispositivo}
     *
     * @throws ErrorDeApp
     */
    public function vincular(string $email, string $clave, string $nombre, ?int $localId): array
    {
        $user = $this->administrador($email, $clave);
        $this->empresaActual->establecer($user->empresa);
        $locales = $user->localesAccesibles()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']);
        $local = $localId === null ? ($locales->count() === 1 ? $locales->first() : null) : $locales->find($localId);

        if ($local === null) {
            throw $locales->isEmpty()
                ? new ErrorDeApp(403, 'sin_local', 'Su usuario no tiene un local activo.')
                : new ErrorDeApp(409, 'elegir_local', 'Elija el local de este equipo.', [
                    'locales' => $locales->map(fn (Local $local): array => ['id' => (string) $local->id, 'nombre' => $local->nombre])->all(),
                ]);
        }

        $token = Str::random(64);
        $dispositivo = new Dispositivo(['local_id' => $local->id, 'nombre' => $nombre]);
        $dispositivo->token_hash = Dispositivo::hashDeToken($token);
        $dispositivo->vinculado_por = $user->id;
        $dispositivo->save();

        return ['token' => $token, 'dispositivo' => $dispositivo];
    }

    /**
     * Equipo del token, si sigue vinculado y su empresa y local están activos. Deja activa su empresa.
     */
    public function dispositivo(?string $token): ?Dispositivo
    {
        if ($token === null || $token === '') {
            return null;
        }

        // El token determina la empresa: aún no hay ninguna activa.
        return $this->siSigueActivo(Dispositivo::withoutGlobalScope(EmpresaScope::class)
            ->vigente()
            ->where('token_hash', Dispositivo::hashDeToken($token))
            ->first());
    }

    /**
     * Sesión del token, si no venció y su persona y equipo siguen habilitados. Deja activa su empresa.
     */
    public function sesion(?string $token): ?SesionApp
    {
        if ($token === null || $token === '') {
            return null;
        }

        $sesion = SesionApp::withoutGlobalScope(EmpresaScope::class)
            ->where('token_hash', Dispositivo::hashDeToken($token))
            ->where('vence_at', '>', now())
            ->first();

        if ($sesion === null) {
            return null;
        }

        $this->empresaActual->establecer($sesion->empresa);
        $dispositivo = $this->siSigueActivo($sesion->dispositivo()->vigente()->first());

        return $dispositivo !== null && $this->consulta($dispositivo)->whereKey($sesion->user_id)->exists() ? $sesion : null;
    }

    /**
     * @return Collection<int, User>
     */
    public function personal(Dispositivo $dispositivo): Collection
    {
        return $this->consulta($dispositivo)->with('roles')->orderBy('name')->orderBy('id')->get();
    }

    /**
     * @return array{token: string, user: User}
     *
     * @throws ErrorDeApp
     */
    public function entrar(Dispositivo $dispositivo, int $usuarioId, string $pin): array
    {
        // Comparte el límite con el ingreso por PIN de la web: son la misma clave y la misma persona.
        $clave = "pin:{$dispositivo->empresa_id}:{$usuarioId}";
        $this->exigirIntentos($clave);
        $this->limite->registrar($clave, 'pin', self::SEGUNDOS_BLOQUEO_PIN);
        $user = $this->consulta($dispositivo)->find($usuarioId);

        if ($user === null || ! Hash::check($pin, $user->pin)) {
            $this->exigirIntentos($clave);

            throw new ErrorDeApp(422, 'pin_incorrecto', 'PIN incorrecto.', ['intentos_restantes' => $this->limite->restantes($clave)]);
        }

        $this->limite->limpiar($clave);
        $token = Str::random(64);

        DB::transaction(function () use ($dispositivo, $user, $token): void {
            // Una persona a la vez por equipo.
            SesionApp::where('dispositivo_id', $dispositivo->id)->delete();
            SesionApp::create([
                'dispositivo_id' => $dispositivo->id,
                'user_id' => $user->id,
                'token_hash' => Dispositivo::hashDeToken($token),
                'vence_at' => now()->addHours(self::HORAS_SESION),
            ]);
            $dispositivo->forceFill(['ultimo_acceso_at' => now()])->save();
        });

        return ['token' => $token, 'user' => $user];
    }

    private function administrador(string $email, string $clave): User
    {
        $limite = 'correo:app:'.Str::transliterate(Str::lower($email)).'|'.request()->ip();

        if ($this->limite->restantes($limite) === 0) {
            throw new ErrorDeApp(429, 'demasiados_intentos', 'Demasiados intentos. Espere un minuto.');
        }

        $this->limite->registrar($limite, 'email', self::SEGUNDOS_BLOQUEO_CORREO);

        /** @var User|null $user */
        $user = Auth::guard('web')->validate(['email' => $email, 'password' => $clave])
            ? Auth::guard('web')->getLastAttempted()
            : throw new ErrorDeApp(401, 'credenciales', __('auth.failed'));

        $motivo = $this->correo->motivoDeRechazo($user)
            ?? ($this->empresaActual->ejecutarComo($user->empresa, fn (): bool => $user->can(Permiso::GestionarDispositivos->value)) ? null : 'Solo el dueño puede vincular un equipo.');

        if ($motivo !== null) {
            throw new ErrorDeApp(403, 'sin_permiso', $motivo);
        }

        $this->limite->limpiar($limite);

        return $user;
    }

    private function siSigueActivo(?Dispositivo $dispositivo): ?Dispositivo
    {
        if ($dispositivo === null || $dispositivo->empresa->estado !== EstadoEmpresa::Activa) {
            return null;
        }

        $this->empresaActual->establecer($dispositivo->empresa);

        return $dispositivo->local?->activo ? $dispositivo : null;
    }

    private function exigirIntentos(string $clave): void
    {
        if ($this->limite->restantes($clave) === 0) {
            throw new ErrorDeApp(423, 'pin_bloqueado', 'PIN bloqueado por 5 intentos fallidos. Espere 5 minutos.');
        }
    }

    /**
     * El dueño trabaja en todos los locales; los demás, en los asignados.
     *
     * @return Builder<User>
     */
    private function consulta(Dispositivo $dispositivo): Builder
    {
        return User::query()
            ->where('activo', true)
            ->whereNotNull('pin')
            ->role(array_column(self::ROLES, 'value'))
            ->where(fn (Builder $query) => $query
                ->role(Rol::Dueno->value)
                ->orWhereHas('locales', fn (Builder $query) => $query->whereKey($dispositivo->local_id)));
    }
}
