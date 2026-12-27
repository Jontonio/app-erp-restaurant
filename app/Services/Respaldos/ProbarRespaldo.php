<?php

namespace App\Services\Respaldos;

use App\Exceptions\RespaldoFallido;
use ZipArchive;

/**
 * Restaura una copia en una base nueva y compara lo que trae con lo que debía traer.
 * Nunca toca la base en uso.
 */
class ProbarRespaldo
{
    public function __construct(private AlmacenRespaldos $almacen, private CifradoRespaldo $cifrado, private ServidorMysql $mysql) {}

    /**
     * @param  bool  $conservar  Deja la base restaurada, para recuperar datos
     * @return array{archivo: string, base: string, cantidades: array<string, int>}
     *
     * @throws RespaldoFallido
     */
    public function handle(?string $archivo = null, bool $conservar = false): array
    {
        $archivo ??= array_key_first($this->almacen->copias()) ?? throw new RespaldoFallido('No hay ninguna copia que probar.');

        return $this->almacen->enCarpetaTemporal(function (string $carpeta) use ($archivo, $conservar): array {
            $contenido = $this->abrir($archivo, $carpeta);
            $base = mb_substr($this->mysql->base(), 0, 40).'_restaurada_'.now()->format('Ymd_His');
            $this->mysql->crearBase($base);
            $correcta = false;

            try {
                $this->mysql->importar("{$carpeta}/base.sql", $base);
                $cantidades = $this->mysql->contarRestaurada($base);
                $this->comparar($contenido, $cantidades);
                $correcta = true;
            } finally {
                if (! $conservar || ! $correcta) {
                    $this->mysql->borrarBase($base);
                }
            }

            $this->almacen->anotarPrueba($archivo);

            return ['archivo' => $archivo, 'base' => $base, 'cantidades' => $cantidades];
        });
    }

    /**
     * Descarga y descifra la copia como un ZIP común.
     */
    public function descifrar(string $archivo, string $destino): void
    {
        $this->almacen->enCarpetaTemporal(function (string $carpeta) use ($archivo, $destino): void {
            $this->almacen->traer($archivo, "{$carpeta}/copia.cifrada");
            $this->cifrado->descifrar("{$carpeta}/copia.cifrada", $destino);
        });
    }

    /**
     * @return array{antes: array<string, int>, despues: array<string, int>}
     */
    private function abrir(string $archivo, string $carpeta): array
    {
        $this->almacen->traer($archivo, "{$carpeta}/copia.cifrada");
        $this->cifrado->descifrar("{$carpeta}/copia.cifrada", "{$carpeta}/copia.zip");
        $zip = new ZipArchive;

        // CHECKCONS revisa también la estructura de los archivos adjuntos.
        if ($zip->open("{$carpeta}/copia.zip", ZipArchive::CHECKCONS) !== true || ! $zip->extractTo($carpeta, ['base.sql', 'contenido.json'])) {
            throw new RespaldoFallido("La copia {$archivo} no se puede abrir.");
        }

        $zip->close();
        $contenido = json_decode((string) file_get_contents("{$carpeta}/contenido.json"), true);

        if (! is_array($contenido['antes'] ?? null) || ! is_array($contenido['despues'] ?? null)) {
            throw new RespaldoFallido("La copia {$archivo} no dice qué debe contener.");
        }

        return $contenido;
    }

    /**
     * @param  array{antes: array<string, int>, despues: array<string, int>}  $contenido
     * @param  array<string, int>  $cantidades
     */
    private function comparar(array $contenido, array $cantidades): void
    {
        foreach ($contenido['antes'] as $nombre => $antes) {
            $despues = $contenido['despues'][$nombre] ?? $antes;
            $hay = $cantidades[$nombre] ?? 0;

            if ($hay < min($antes, $despues) || $hay > max($antes, $despues)) {
                throw new RespaldoFallido("La copia restaurada no coincide: {$nombre} tiene {$hay} y debía tener {$antes}.");
            }
        }
    }
}
