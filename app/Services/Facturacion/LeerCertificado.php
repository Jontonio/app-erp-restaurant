<?php

namespace App\Services\Facturacion;

use App\Exceptions\FacturacionRechazada;
use Carbon\CarbonImmutable;
use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use SensitiveParameter;

/**
 * Convierte el certificado digital (.pfx, .p12 o .pem) al PEM que usa la firma, y
 * comprueba que sirva para firmar.
 */
class LeerCertificado
{
    /**
     * @return array{certificado: string, certificado_titular: string, certificado_con_ruc: bool, certificado_vence_at: CarbonImmutable}
     */
    public function handle(#[SensitiveParameter] string $contenido, #[SensitiveParameter] string $clave, string $ruc): array
    {
        [$certificado, $llave] = $this->abrir($contenido, $clave);

        if (! openssl_x509_check_private_key($certificado, $llave)) {
            throw new FacturacionRechazada('La clave privada no corresponde al certificado.');
        }

        if ((openssl_pkey_get_details($llave)['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new FacturacionRechazada('El certificado debe usar una clave RSA.');
        }

        $datos = openssl_x509_parse($certificado);
        $desde = CarbonImmutable::createFromTimestamp($datos['validFrom_time_t'], config('app.timezone'));
        $vence = CarbonImmutable::createFromTimestamp($datos['validTo_time_t'], config('app.timezone'));

        if ($vence->isPast()) {
            throw new FacturacionRechazada("El certificado venció el {$vence->format('d/m/Y')}.");
        }

        if ($desde->isFuture()) {
            throw new FacturacionRechazada("El certificado recién vale desde el {$desde->format('d/m/Y')}.");
        }

        openssl_x509_export($certificado, $pemCertificado);

        return [
            'certificado' => $this->exportarLlave($llave).$pemCertificado,
            'certificado_titular' => mb_substr($this->titular($datos['subject']), 0, 255),
            'certificado_con_ruc' => $this->mencionaRuc($certificado, $ruc),
            'certificado_vence_at' => $vence,
        ];
    }

    /**
     * El certificado guardado o recién leído nombra ese RUC.
     */
    public function mencionaRuc(#[SensitiveParameter] OpenSSLCertificate|string $certificado, string $ruc): bool
    {
        return str_contains((string) json_encode(openssl_x509_parse($certificado)['subject'] ?? []), $ruc);
    }

    /**
     * @return array{OpenSSLCertificate, OpenSSLAsymmetricKey}
     */
    private function abrir(#[SensitiveParameter] string $contenido, #[SensitiveParameter] string $clave): array
    {
        $this->olvidarErrores();
        $partes = ['cert' => $contenido, 'pkey' => $contenido];

        if (! str_contains($contenido, '-----BEGIN') && ! openssl_pkcs12_read($contenido, $partes, $clave)) {
            throw new FacturacionRechazada(str_contains($this->olvidarErrores(), 'unsupported')
                ? 'El certificado usa un cifrado antiguo que este servidor no abre. Pide a tu proveedor el archivo .pem o un .pfx con cifrado AES.'
                : 'No se pudo abrir el certificado. Revisa el archivo y su contraseña.');
        }

        $certificado = @openssl_x509_read($partes['cert'] ?? '');
        $llave = @openssl_pkey_get_private($partes['pkey'] ?? '', $clave);

        if ($certificado === false || $llave === false) {
            throw new FacturacionRechazada('El archivo debe traer el certificado y su clave privada. Revisa también la contraseña.');
        }

        return [$certificado, $llave];
    }

    /**
     * PHP exige un openssl.cnf para exportar, y en Windows no siempre lo encuentra.
     */
    private function exportarLlave(OpenSSLAsymmetricKey $llave): string
    {
        $configuracion = tempnam(sys_get_temp_dir(), 'ssl');
        file_put_contents($configuracion, "[req]\ndistinguished_name=dn\n[dn]\n");

        try {
            if (! openssl_pkey_export($llave, $pem, null, ['config' => $configuracion])) {
                throw new FacturacionRechazada('No se pudo leer la clave privada del certificado.');
            }

            return $pem;
        } finally {
            unlink($configuracion);
        }
    }

    /**
     * @param  array<string, string|list<string>>  $sujeto
     */
    private function titular(array $sujeto): string
    {
        $nombre = $sujeto['O'] ?? $sujeto['CN'] ?? 'Sin nombre';

        return is_array($nombre) ? implode(', ', $nombre) : $nombre;
    }

    private function olvidarErrores(): string
    {
        $errores = '';

        while ($error = openssl_error_string()) {
            $errores .= $error;
        }

        return $errores;
    }
}
