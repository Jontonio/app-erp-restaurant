<?php

namespace App\Services\Produccion;

use App\Enums\Permiso;
use App\Exceptions\RespaldoFallido;
use App\Models\AdministradorPlataforma;
use App\Models\Empresa;
use App\Services\Respaldos\CifradoRespaldo;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Lo que debe estar bien antes de abrir el sistema a un local. Los errores impiden
 * abrir; los avisos quedan a criterio de quien instala.
 */
class RevisarProduccion
{
    /** Los crea el seeder de desarrollo, con contraseñas conocidas. */
    private const RUC_DEMO = ['20000000001', '20000000002'];

    private const CORREO_DEMO = 'admin@plataforma.test';

    public function __construct(private CifradoRespaldo $cifrado) {}

    /**
     * @return array{errores: list<string>, avisos: list<string>}
     */
    public function handle(): array
    {
        $errores = [...$this->aplicacion(), ...$this->procesos(), ...$this->respaldos()];

        try {
            $errores = [...$errores, ...$this->base()];
        } catch (Throwable $e) {
            report($e);
            $errores[] = 'No se pudo leer la base de datos. Revisa las variables DB_*.';
        }

        return ['errores' => $errores, 'avisos' => $this->avisos()];
    }

    /**
     * @return list<string>
     */
    private function aplicacion(): array
    {
        $direccion = parse_url((string) config('app.url'));
        $host = $direccion['host'] ?? '';

        return $this->mensajes([
            'APP_ENV debe ser production: sin eso no corren las copias ni los avisos.' => ! app()->isProduction(),
            'APP_DEBUG debe ser false: muestra contraseñas en las páginas de error.' => (bool) config('app.debug'),
            'Falta APP_KEY. Créala con "php artisan key:generate".' => blank(config('app.key')),
            'APP_URL debe empezar con https://. Sin HTTPS las tabletas no trabajan sin conexión.' => ($direccion['scheme'] ?? '') !== 'https',
            'APP_URL debe llevar el dominio, no una dirección IP ni localhost.' => ! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false,
            'SESSION_SECURE_COOKIE debe ser true.' => config('session.secure') !== true,
            'APP_TIMEZONE debe ser America/Lima: define la fecha de los comprobantes.' => config('app.timezone') !== 'America/Lima',
            'Faltan las pantallas compiladas. Ejecuta "npm ci" y "npm run build".' => ! is_file(public_path('build/manifest.json')),
            'No se puede escribir en storage.' => ! is_writable(storage_path('app')) || ! is_writable(storage_path('logs')),
        ]);
    }

    /**
     * @return list<string>
     */
    private function procesos(): array
    {
        $reverb = config('broadcasting.connections.reverb');

        return $this->mensajes([
            'QUEUE_CONNECTION no puede ser sync: cobrar esperaría a SUNAT.' => in_array(config('queue.default'), ['sync', 'null', 'deferred'], true),
            'CACHE_STORE debe ser database o redis: los procesos comparten señales por ahí.' => in_array(config('cache.default'), ['array', 'null', 'file'], true),
            'BROADCAST_CONNECTION debe ser reverb.' => config('broadcasting.default') !== 'reverb',
            'Faltan REVERB_APP_ID, REVERB_APP_KEY o REVERB_APP_SECRET.' => blank($reverb['key'] ?? null) || blank($reverb['secret'] ?? null) || blank($reverb['app_id'] ?? null),
            'REVERB_HOST debe ser el dominio de APP_URL, con REVERB_SCHEME=https.' => ($reverb['options']['host'] ?? null) !== parse_url((string) config('app.url'), PHP_URL_HOST) || ($reverb['options']['scheme'] ?? null) !== 'https',
        ]);
    }

    /**
     * @return list<string>
     */
    private function respaldos(): array
    {
        try {
            $this->cifrado->clave();
        } catch (RespaldoFallido $e) {
            return [$e->getMessage()];
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function base(): array
    {
        $conexion = config('database.connections.'.config('database.default'));
        $migrador = app('migrator');

        if (! $migrador->repositoryExists()) {
            return ['La base está vacía. Ejecuta "php artisan migrate --force".'];
        }

        $pendientes = array_diff(array_keys($migrador->getMigrationFiles(database_path('migrations'))), $migrador->getRepository()->getRan());

        if ($pendientes !== []) {
            return ['Migraciones sin ejecutar: '.count($pendientes).'. Ejecuta "php artisan migrate --force".'];
        }

        $permisos = DB::table('permissions')->pluck('name')->all();

        return $this->mensajes([
            'DB_USERNAME no puede ser root: usa un usuario solo para esta base.' => ($conexion['username'] ?? '') === 'root',
            'Falta DB_PASSWORD.' => blank($conexion['password'] ?? null),
            'Faltan permisos nuevos. Ejecuta "php artisan db:seed --class=RolSeeder --force".' => array_diff(array_column(Permiso::cases(), 'value'), $permisos) !== [],
            'No hay un superadministrador activo. Créalo con "php artisan plataforma:crear-admin".' => AdministradorPlataforma::where('activo', true)->doesntExist(),
            'Hay cuentas de demostración, con contraseñas conocidas. Usa una base nueva.' => AdministradorPlataforma::where('email', self::CORREO_DEMO)->exists() || Empresa::whereIn('ruc', self::RUC_DEMO)->exists(),
        ]);
    }

    /**
     * @return list<string>
     */
    private function avisos(): array
    {
        return $this->mensajes([
            'Los correos no salen: MAIL_MAILER es '.config('mail.default').'.' => in_array(config('mail.default'), ['log', 'array'], true),
            'Falta SOPORTE_CORREO: nadie recibirá los avisos de fallas.' => blank(config('vigilancia.correo')),
            'Las copias se guardan en una carpeta. Si está en este mismo servidor, se pierden con él: usa RESPALDO_DISCO=s3.' => config('filesystems.disks.'.config('respaldos.disco').'.driver') === 'local',
            'FACTURACION_PRODUCCION es false: las boletas y facturas salen como prueba, sin valor tributario.' => ! config('facturacion.produccion'),
        ]);
    }

    /**
     * @param  array<string, bool>  $condiciones  Si cada mensaje corresponde
     * @return list<string>
     */
    private function mensajes(array $condiciones): array
    {
        return array_keys(array_filter($condiciones));
    }
}
