<?php

use App\Enums\CanalVenta;
use App\Enums\RegimenIgv;
use App\Enums\TipoControlStock;
use App\Models\Local;
use App\Models\Producto;
use App\Models\RegimenEmpresa;
use App\Services\Facturacion\CanalSunat;
use App\Services\Facturacion\ConfigurarFacturacion;
use App\Services\Facturacion\LeerCertificado;
use App\Services\Stock\ConfigurarControl;
use App\Support\EmpresaActual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\CanalSunatFalso;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => app()->instance(CanalSunat::class, new CanalSunatFalso))
    ->in('Feature');

/**
 * Pollo a la brasa en 1/4, 1/2 y entero, contado en octavos, con la empresa activa.
 */
function polloPorOctavos(Local $local): Producto
{
    app(EmpresaActual::class)->establecer($local->empresa);
    $pollo = Producto::factory()->enVenta($local, '18.00')->create(['nombre' => 'Pollo a la brasa']);
    $pollo->variantes()->first()->update(['nombre' => '1/4']);

    foreach (['1/2' => '34.00', 'Entero' => '62.00'] as $nombre => $precio) {
        $pollo->variantes()->create(['nombre' => $nombre])->precios()->create(['local_id' => $local->id, 'canal' => CanalVenta::Salon, 'precio' => $precio]);
    }

    app(ConfigurarControl::class)->handle($pollo, TipoControlStock::Fraccion, $pollo->variantes()->pluck('id')->combine([2, 4, 8])->all());

    return $pollo->refresh();
}

/**
 * Certificado de prueba firmado por sí mismo, con su clave privada.
 *
 * @return array{pfx: string, pem: string}
 */
function certificadoDePrueba(string $ruc, string $clave = 'secreta', int $dias = 365): array
{
    $archivo = tempnam(sys_get_temp_dir(), 'ssl');
    file_put_contents($archivo, "[req]\ndistinguished_name=dn\n[dn]\n");
    $opciones = ['config' => $archivo, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
    $llave = openssl_pkey_new($opciones);
    $certificado = openssl_csr_sign(openssl_csr_new(['O' => 'Pollería de Prueba', 'CN' => "Firma {$ruc}"], $llave, $opciones), null, $llave, $dias, $opciones);
    openssl_pkcs12_export($certificado, $pfx, $llave, $clave);
    openssl_x509_export($certificado, $pem);
    openssl_pkey_export($llave, $pemLlave, null, $opciones);
    unlink($archivo);

    return ['pfx' => $pfx, 'pem' => $pemLlave.$pem];
}

/**
 * Deja la empresa del local lista para emitir, con la tasa especial de restaurantes.
 */
function configurarEmisor(Local $local): void
{
    app(EmpresaActual::class)->establecer($local->empresa);
    $configurar = app(ConfigurarFacturacion::class);
    $configurar->domicilio(['direccion' => 'Av. Uno 123', 'ubigeo' => '150101', 'departamento' => 'Lima', 'provincia' => 'Lima', 'distrito' => 'Lima']);
    // Desde antes de cualquier fecha a la que viajen las pruebas; el servicio solo acepta desde hoy.
    RegimenEmpresa::create(['regimen' => RegimenIgv::RestauranteMype, 'desde' => '2026-01-01']);
    $configurar->certificado(app(LeerCertificado::class)->handle(certificadoDePrueba($local->empresa->ruc)['pfx'], 'secreta', $local->empresa->ruc));
}
