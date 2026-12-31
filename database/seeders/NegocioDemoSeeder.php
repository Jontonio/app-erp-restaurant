<?php

namespace Database\Seeders;

use App\Enums\RegimenIgv;
use App\Enums\Rol;
use App\Models\ConfiguracionApp;
use App\Models\DatosFiscales;
use App\Models\Empresa;
use App\Models\Local;
use App\Models\RegimenEmpresa;
use App\Models\User;
use App\Services\Acceso\GuardarUsuario;
use App\Services\Facturacion\ConfigurarFacturacion;
use App\Services\Facturacion\LeerCertificado;
use App\Support\EmpresaActual;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Deja la pollería de demostración lista para emitir boletas y facturas al ambiente de pruebas
 * de SUNAT, y con la portada de su app. Domicilio y certificado son inventados: no sirven para emitir
 * de verdad. No reemplaza lo que ya se haya configurado.
 */
class NegocioDemoSeeder extends Seeder
{
    private const RUC = '20000000001';

    public function run(): void
    {
        if (app()->isProduction() || config('facturacion.produccion')) {
            throw new RuntimeException('Estos datos son de prueba: no se cargan en un servidor real.');
        }

        app(EmpresaActual::class)->ejecutarComo(Empresa::where('ruc', self::RUC)->firstOrFail(), function (): void {
            $this->facturacion(app(ConfigurarFacturacion::class));
            $this->app(app(EmpresaActual::class));
            $this->contador();
        });
    }

    private function facturacion(ConfigurarFacturacion $configurar): void
    {
        $datos = DatosFiscales::actuales();

        if (blank($datos->direccion)) {
            $configurar->domicilio(['direccion' => 'Av. Demostración 123', 'ubigeo' => '150101', 'departamento' => 'Lima', 'provincia' => 'Lima', 'distrito' => 'Lima']);
        }

        if (RegimenEmpresa::doesntExist()) {
            $configurar->regimen(RegimenIgv::RestauranteMype, today()->toImmutable());
        }

        if (blank($datos->certificado)) {
            $configurar->certificado(app(LeerCertificado::class)->handle($this->certificado(), '', self::RUC));
        }
    }

    private function app(EmpresaActual $empresa): void
    {
        if (ConfiguracionApp::exists()) {
            return;
        }

        $portada = $empresa->rutaArchivo('app/portada-demo.jpg');
        Storage::disk('local')->put($portada, file_get_contents(database_path('seeders/fotos/portada.jpg')));
        ConfiguracionApp::create(['nombre' => 'Pollería Demo', 'lema' => 'Recién salido de la brasa', 'portada' => $portada, 'mensaje_ticket' => 'Gracias por su compra']);
    }

    /**
     * Entra al panel, no a la app. Usa la contraseña de los demás usuarios de demostración.
     */
    private function contador(): void
    {
        if (User::where('email', 'contador@demo.test')->doesntExist()) {
            app(GuardarUsuario::class)->handle(new User, Rol::Contador, [
                'name' => 'Contador Demo', 'email' => 'contador@demo.test', 'password' => 'password', 'pin' => null,
                'activo' => true, 'locales' => Local::pluck('id')->all(),
            ]);
        }
    }

    /**
     * Certificado firmado por sí mismo: SUNAT solo lo acepta en su ambiente de pruebas.
     */
    private function certificado(): string
    {
        $archivo = tempnam(sys_get_temp_dir(), 'ssl');
        file_put_contents($archivo, "[req]\ndistinguished_name=dn\n[dn]\n");

        try {
            $opciones = ['config' => $archivo, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
            $llave = openssl_pkey_new($opciones);
            $certificado = openssl_csr_sign(openssl_csr_new(['O' => 'Certificado de prueba', 'CN' => 'Firma '.self::RUC], $llave, $opciones), null, $llave, 365, $opciones);
            openssl_x509_export($certificado, $pem);
            openssl_pkey_export($llave, $pemLlave, null, $opciones);

            return $pemLlave.$pem;
        } finally {
            unlink($archivo);
        }
    }
}
