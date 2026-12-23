<?php

namespace App\Services\Plataforma;

use App\Enums\Rol;
use App\Enums\Rubro;
use App\Enums\TipoEstacion;
use App\Models\Empresa;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\User;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\DB;

class AltaEmpresa
{
    public function __construct(private EmpresaActual $empresaActual) {}

    /**
     * Crea la empresa con su primer local, dos estaciones básicas y su dueño, todo o nada.
     *
     * @param  array{ruc: string, razon_social: string, rubro: Rubro, local: string, dueno: string, email: string, password: string}  $datos
     */
    public function handle(array $datos): Empresa
    {
        return DB::transaction(function () use ($datos): Empresa {
            $empresa = Empresa::create([
                'ruc' => $datos['ruc'],
                'razon_social' => $datos['razon_social'],
                'rubro' => $datos['rubro'],
            ]);

            $this->empresaActual->ejecutarComo($empresa, function () use ($datos): void {
                $local = Local::create(['nombre' => $datos['local']]);

                foreach ([TipoEstacion::Cocina, TipoEstacion::Bar] as $tipo) {
                    Estacion::create(['local_id' => $local->id, 'nombre' => $tipo->etiqueta(), 'tipo' => $tipo]);
                }

                $dueno = User::create([
                    'name' => $datos['dueno'],
                    'email' => $datos['email'],
                    'password' => $datos['password'],
                ]);

                $dueno->locales()->attach($local);
                $dueno->assignRole(Rol::Dueno);
            });

            return $empresa;
        });
    }
}
