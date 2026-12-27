<?php

namespace Database\Seeders;

use App\Enums\Rol;
use App\Enums\Rubro;
use App\Models\AdministradorPlataforma;
use App\Models\Empresa;
use App\Models\Local;
use App\Models\User;
use App\Services\Acceso\GuardarUsuario;
use App\Services\Plataforma\AltaEmpresa;
use App\Support\EmpresaActual;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolSeeder::class);

        // Los datos de prueba solo existen en desarrollo.
        if (! app()->isLocal()) {
            return;
        }

        AdministradorPlataforma::firstOrCreate(
            ['email' => 'admin@plataforma.test'],
            ['name' => 'Superadministrador Demo', 'password' => 'password'],
        );

        $this->crearDemo('20000000001', 'Pollería Demo S.A.C.', Rubro::Polleria, 'dueno@demo.test');
        $this->crearDemo('20000000002', 'Chifa Demo S.A.C.', Rubro::Chifa, 'dueno@chifa.test');
        $this->call([CartaDemoSeeder::class, MesasDemoSeeder::class, CajaDemoSeeder::class, RecetasDemoSeeder::class]);
    }

    private function crearDemo(string $ruc, string $razonSocial, Rubro $rubro, string $email): void
    {
        if (Empresa::where('ruc', $ruc)->exists()) {
            return;
        }

        $empresa = app(AltaEmpresa::class)->handle([
            'ruc' => $ruc,
            'razon_social' => $razonSocial,
            'rubro' => $rubro,
            'local' => 'Local principal',
            'dueno' => 'Dueño Demo',
            'email' => $email,
            'password' => 'password',
        ]);

        app(EmpresaActual::class)->ejecutarComo($empresa, function (): void {
            $locales = Local::pluck('id')->all();
            // Con este PIN el dueño autoriza anulaciones en la tableta del mozo.
            User::where('name', 'Dueño Demo')->firstOrFail()->update(['pin' => '9999']);

            foreach (Rol::personal() as $rol) {
                app(GuardarUsuario::class)->handle(new User, $rol, [
                    'name' => 'Demo '.$rol->etiqueta(),
                    'email' => null,
                    'password' => null,
                    'pin' => '1234',
                    'activo' => true,
                    'locales' => $locales,
                ]);
            }
        });
    }
}
