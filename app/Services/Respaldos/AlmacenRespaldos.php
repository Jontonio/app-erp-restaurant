<?php

namespace App\Services\Respaldos;

use App\Exceptions\RespaldoFallido;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Las copias guardadas y su estado. Se lee del mismo almacén, no de la base: si la base
 * se pierde, sigue diciendo qué copias hay.
 */
class AlmacenRespaldos
{
    /** Una copia diaria con dos horas de margen. */
    private const HORAS_SIN_COPIA = 26;

    /** Una prueba mensual con unos días de margen. */
    private const DIAS_SIN_PRUEBA = 35;

    private const FORMATO = 'Y-m-d_His';

    private const EXTENSION = '.respaldo';

    private const PRUEBA = 'ultima-prueba.json';

    public function disco(): Filesystem
    {
        return Storage::disk(config('respaldos.disco'));
    }

    /**
     * De la más nueva a la más antigua. Ignora los archivos que no son copias.
     *
     * @return array<string, CarbonImmutable> Fecha por archivo
     */
    public function copias(): array
    {
        $copias = [];

        foreach ($this->disco()->files() as $archivo) {
            $nombre = Str::before($archivo, self::EXTENSION);

            if (Str::endsWith($archivo, self::EXTENSION) && CarbonImmutable::canBeCreatedFromFormat($nombre, self::FORMATO)) {
                $copias[$archivo] = CarbonImmutable::createFromFormat(self::FORMATO, $nombre);
            }
        }

        arsort($copias);

        return $copias;
    }

    public function guardar(string $ruta): string
    {
        $archivo = now()->format(self::FORMATO).self::EXTENSION;
        $flujo = fopen($ruta, 'rb');

        try {
            $guardado = $this->disco()->writeStream($archivo, $flujo);
        } finally {
            if (is_resource($flujo)) {
                fclose($flujo);
            }
        }

        if ($guardado === false || $this->disco()->size($archivo) !== filesize($ruta)) {
            throw new RespaldoFallido('La copia no llegó completa al almacén.');
        }

        return $archivo;
    }

    public function traer(string $archivo, string $destino): void
    {
        $flujo = $this->disco()->exists($archivo) ? $this->disco()->readStream($archivo) : null;

        if ($flujo === null) {
            throw new RespaldoFallido("No existe la copia {$archivo}.");
        }

        try {
            if (file_put_contents($destino, $flujo) !== $this->disco()->size($archivo)) {
                throw new RespaldoFallido("No se pudo descargar completa la copia {$archivo}.");
            }
        } finally {
            fclose($flujo);
        }
    }

    /**
     * Borra las copias vencidas. La más nueva se conserva siempre.
     *
     * @return int Cuántas borró
     */
    public function limpiar(): int
    {
        $limite = now()->subDays(max(1, config('respaldos.dias')));
        $vencidas = array_filter(array_slice($this->copias(), 1), fn (CarbonImmutable $fecha): bool => $fecha->lt($limite));

        foreach (array_keys($vencidas) as $archivo) {
            $this->disco()->delete($archivo);
        }

        return count($vencidas);
    }

    public function anotarPrueba(string $archivo): void
    {
        $this->disco()->put(self::PRUEBA, json_encode(['fecha' => now()->toIso8601String(), 'archivo' => $archivo]));
    }

    public function ultimaPrueba(): ?CarbonImmutable
    {
        $datos = $this->disco()->exists(self::PRUEBA) ? json_decode((string) $this->disco()->get(self::PRUEBA), true) : null;

        return isset($datos['fecha']) ? CarbonImmutable::parse($datos['fecha'])->setTimezone(config('app.timezone')) : null;
    }

    /**
     * Qué está mal con las copias, o nulo si todo está al día.
     */
    public function problema(): ?string
    {
        if (! CifradoRespaldo::configurado()) {
            return 'Las copias de seguridad no están configuradas: falta RESPALDO_CLAVE.';
        }

        $ultima = array_values($this->copias())[0] ?? null;
        $prueba = $this->ultimaPrueba();

        return match (true) {
            $ultima === null => 'Todavía no hay ninguna copia de seguridad.',
            $ultima->lt(now()->subHours(self::HORAS_SIN_COPIA)) => "La última copia de seguridad es del {$ultima->format('d/m/Y H:i')}.",
            $prueba === null => 'Nunca se probó restaurar una copia de seguridad.',
            $prueba->lt(now()->subDays(self::DIAS_SIN_PRUEBA)) => "La última prueba de restauración es del {$prueba->format('d/m/Y')}.",
            default => null,
        };
    }

    /**
     * Carpeta de trabajo que se borra al terminar: ahí los datos están sin cifrar.
     *
     * @template T
     *
     * @param  Closure(string): T  $trabajo
     * @return T
     */
    public function enCarpetaTemporal(Closure $trabajo): mixed
    {
        $carpeta = storage_path('app/respaldos-temporales/'.Str::uuid());
        File::ensureDirectoryExists($carpeta, 0700);

        try {
            return $trabajo($carpeta);
        } finally {
            File::deleteDirectory($carpeta);
        }
    }
}
