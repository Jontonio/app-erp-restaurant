<?php

namespace App\Services\Respaldos;

use App\Exceptions\RespaldoFallido;

/**
 * Cifra y descifra archivos por partes, sin cargarlos en memoria. Al descifrar detecta
 * una clave equivocada y un archivo cambiado o cortado.
 */
class CifradoRespaldo
{
    private const FIRMA = 'ERPRESP1';

    private const PARTE = 1048576;

    public static function claveNueva(): string
    {
        return base64_encode(sodium_crypto_secretstream_xchacha20poly1305_keygen());
    }

    public static function configurado(): bool
    {
        return filled(config('respaldos.clave'));
    }

    public function cifrar(string $origen, string $destino): void
    {
        $clave = $this->clave();
        [$entrada, $salida] = $this->abrir($origen, $destino);

        try {
            [$estado, $cabecera] = sodium_crypto_secretstream_xchacha20poly1305_init_push($clave);
            $this->escribir($salida, self::FIRMA.$cabecera);
            $parte = (string) stream_get_contents($entrada, self::PARTE);

            do {
                $siguiente = (string) stream_get_contents($entrada, self::PARTE);
                $etiqueta = $siguiente === ''
                    ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                    : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                $this->escribir($salida, sodium_crypto_secretstream_xchacha20poly1305_push($estado, $parte, '', $etiqueta));
                $parte = $siguiente;
            } while ($parte !== '');
        } finally {
            fclose($entrada);
            fclose($salida);
        }
    }

    public function descifrar(string $origen, string $destino): void
    {
        $clave = $this->clave();
        [$entrada, $salida] = $this->abrir($origen, $destino);

        try {
            $firma = stream_get_contents($entrada, strlen(self::FIRMA));
            $cabecera = (string) stream_get_contents($entrada, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);

            if ($firma !== self::FIRMA || strlen($cabecera) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new RespaldoFallido('El archivo no es una copia de seguridad de este sistema.');
            }

            $estado = sodium_crypto_secretstream_xchacha20poly1305_init_pull($cabecera, $clave);
            $terminado = false;

            while (! $terminado) {
                $parte = (string) stream_get_contents($entrada, self::PARTE + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
                $claro = strlen($parte) < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES
                    ? false
                    : sodium_crypto_secretstream_xchacha20poly1305_pull($estado, $parte);

                if ($claro === false) {
                    throw new RespaldoFallido('No se pudo descifrar la copia: la clave es otra, o el archivo está dañado o incompleto.');
                }

                $this->escribir($salida, $claro[0]);
                $terminado = $claro[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }
        } finally {
            fclose($entrada);
            fclose($salida);
        }
    }

    /**
     * @throws RespaldoFallido Si falta la clave o no sirve
     */
    public function clave(): string
    {
        $clave = base64_decode((string) config('respaldos.clave'), true);

        if ($clave === false || strlen($clave) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RespaldoFallido('Falta RESPALDO_CLAVE o no es válida. Créala con "php artisan respaldo:clave".');
        }

        return $clave;
    }

    /**
     * @return array{resource, resource}
     */
    private function abrir(string $origen, string $destino): array
    {
        $entrada = is_file($origen) ? fopen($origen, 'rb') : false;
        $salida = $entrada === false ? false : fopen($destino, 'wb');

        if ($entrada === false || $salida === false) {
            throw new RespaldoFallido('No se pudo abrir '.($entrada === false ? $origen : $destino).'.');
        }

        return [$entrada, $salida];
    }

    /**
     * @param  resource  $salida
     */
    private function escribir($salida, string $datos): void
    {
        if (fwrite($salida, $datos) !== strlen($datos)) {
            throw new RespaldoFallido('No se pudo escribir la copia. Revisa el espacio en disco.');
        }
    }
}
