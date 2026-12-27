<?php

namespace App\Services\Respaldos;

use App\Exceptions\RespaldoFallido;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/**
 * Usa mysqldump y mysql con la conexión de la aplicación. La contraseña va por el
 * entorno del proceso, no en la línea de comandos.
 */
class ServidorMysql
{
    private const SEGUNDOS = 3600;

    /** Lo que no puede faltar en una copia. */
    private const TABLAS = [
        'migrations', 'empresas', 'users', 'pedidos', 'pedido_items', 'ventas', 'pagos',
        'comprobantes', 'envios_sunat', 'movimientos_stock', 'movimientos_insumos', 'auditoria',
    ];

    public function base(): string
    {
        return DB::connection()->getDatabaseName();
    }

    /**
     * Copia de un mismo instante, sin detener las ventas.
     */
    public function volcar(string $archivo): void
    {
        $this->correr('mysqldump', [
            // Sin tablespaces: pedirlos exige un permiso que el usuario del sistema no debe tener.
            '--no-tablespaces', '--single-transaction', '--quick', '--routines', '--triggers', '--hex-blob',
            '--default-character-set=utf8mb4', "--result-file={$archivo}", $this->base(),
        ]);
    }

    public function crearBase(string $base): void
    {
        $this->consultar("CREATE DATABASE `{$base}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    public function borrarBase(string $base): void
    {
        $this->consultar("DROP DATABASE `{$base}`");
    }

    public function importar(string $archivo, string $base): void
    {
        $entrada = fopen($archivo, 'rb');

        if ($entrada === false) {
            throw new RespaldoFallido('La copia no trae la base de datos.');
        }

        try {
            $this->correr('mysql', ['--default-character-set=utf8mb4', $base], $entrada);
        } finally {
            fclose($entrada);
        }
    }

    /**
     * Tablas, reglas que impiden editar registros (triggers) y filas de las tablas principales.
     *
     * @return array<string, int>
     */
    public function contar(): array
    {
        return collect(DB::select($this->sqlConteo($this->base())))
            ->mapWithKeys(fn (object $fila): array => [$fila->nombre => (int) $fila->total])
            ->all();
    }

    /**
     * Lo mismo en una base restaurada, con otra conexión: dentro de una transacción, la de
     * la aplicación dejaría sus tablas bloqueadas y no se podría borrar.
     *
     * @return array<string, int>
     */
    public function contarRestaurada(string $base): array
    {
        $salida = trim($this->correr('mysql', ['--batch', '--skip-column-names', '-e', $this->sqlConteo($base)]));

        return collect(preg_split('/\R/', $salida))
            ->mapWithKeys(function (string $fila): array {
                [$nombre, $total] = explode("\t", $fila);

                return [$nombre => (int) $total];
            })
            ->all();
    }

    private function sqlConteo(string $base): string
    {
        return implode(' UNION ALL ', [
            "SELECT 'tablas' nombre, COUNT(*) total FROM information_schema.tables WHERE table_schema = '{$base}' AND table_type = 'BASE TABLE'",
            "SELECT 'triggers', COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '{$base}'",
            ...array_map(fn (string $tabla): string => "SELECT '{$tabla}', COUNT(*) FROM `{$base}`.`{$tabla}`", self::TABLAS),
        ]);
    }

    private function consultar(string $sql): void
    {
        $this->correr('mysql', ['-e', $sql]);
    }

    /**
     * @param  list<string>  $argumentos
     * @param  resource|null  $entrada
     */
    private function correr(string $programa, array $argumentos, $entrada = null): string
    {
        $conexion = DB::connection();
        $carpeta = rtrim((string) config('respaldos.carpeta_mysql'), '/\\');
        $donde = filled($conexion->getConfig('unix_socket'))
            ? ["--socket={$conexion->getConfig('unix_socket')}"]
            : ["--host={$conexion->getConfig('host')}", "--port={$conexion->getConfig('port')}"];

        $proceso = Process::timeout(self::SEGUNDOS)->env(['MYSQL_PWD' => (string) $conexion->getConfig('password')]);

        if ($entrada !== null) {
            $proceso->input($entrada);
        }

        $resultado = $proceso->run([
            $carpeta === '' ? $programa : "{$carpeta}/{$programa}",
            ...$donde,
            "--user={$conexion->getConfig('username')}",
            ...$argumentos,
        ]);

        if ($resultado->failed()) {
            throw new RespaldoFallido("{$programa} falló: ".mb_substr(trim($resultado->errorOutput()) ?: 'sin detalle', 0, 500));
        }

        return $resultado->output();
    }
}
