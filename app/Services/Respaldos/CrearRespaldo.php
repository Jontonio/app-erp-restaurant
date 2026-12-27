<?php

namespace App\Services\Respaldos;

use App\Exceptions\RespaldoFallido;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Una copia: la base de datos y los archivos de las empresas en un ZIP cifrado, con las
 * cantidades que debe tener al restaurarla.
 */
class CrearRespaldo
{
    /** Carpetas que se pueden perder. */
    private const SIN_COPIAR = ['livewire-tmp/', 'aceptacion-sunat/'];

    public function __construct(private AlmacenRespaldos $almacen, private CifradoRespaldo $cifrado, private ServidorMysql $mysql) {}

    /**
     * @return string Nombre de la copia
     *
     * @throws RespaldoFallido
     */
    public function handle(): string
    {
        // Sin clave no se empieza: la copia no se guardaría.
        $this->cifrado->clave();

        $archivo = $this->almacen->enCarpetaTemporal(function (string $carpeta): string {
            // Se sigue vendiendo mientras se copia: lo guardado queda entre los dos conteos.
            $antes = $this->mysql->contar();
            $this->mysql->volcar("{$carpeta}/base.sql");
            $despues = $this->mysql->contar();

            $this->comprimir($carpeta, ['base' => $this->mysql->base(), 'fecha' => now()->toIso8601String(), 'antes' => $antes, 'despues' => $despues]);
            $this->cifrado->cifrar("{$carpeta}/copia.zip", "{$carpeta}/copia.cifrada");

            return $this->almacen->guardar("{$carpeta}/copia.cifrada");
        });

        // Solo después de tener la nueva.
        $this->almacen->limpiar();

        return $archivo;
    }

    /**
     * @param  array<string, mixed>  $contenido
     */
    private function comprimir(string $carpeta, array $contenido): void
    {
        $zip = new ZipArchive;
        $abierto = $zip->open("{$carpeta}/copia.zip", ZipArchive::CREATE) === true
            && $zip->addFile("{$carpeta}/base.sql", 'base.sql')
            && $zip->addFromString('contenido.json', json_encode($contenido, JSON_PRETTY_PRINT));

        if (! $abierto) {
            throw new RespaldoFallido('No se pudo armar la copia.');
        }

        $disco = Storage::disk('local');

        foreach ($disco->allFiles() as $archivo) {
            if (! Str::startsWith($archivo, self::SIN_COPIAR) && basename($archivo) !== '.gitignore') {
                $zip->addFile($disco->path($archivo), "archivos/{$archivo}");
            }
        }

        if (! $zip->close()) {
            throw new RespaldoFallido('No se pudo terminar la copia. Revisa el espacio en disco.');
        }
    }
}
