<?php

namespace Database\Seeders;

use App\Models\Empresa;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Salon;
use App\Support\EmpresaActual;
use Illuminate\Database\Seeder;

/**
 * Dos salones de ejemplo para la pollería demo.
 */
class MesasDemoSeeder extends Seeder
{
    public function run(): void
    {
        $empresa = Empresa::firstWhere('ruc', '20000000001');

        if ($empresa === null) {
            return;
        }

        app(EmpresaActual::class)->ejecutarComo($empresa, function (): void {
            if (Salon::exists()) {
                return;
            }

            $local = Local::orderBy('id')->firstOrFail();
            $numero = 1;

            foreach (['Salón principal' => 8, 'Terraza' => 4] as $nombre => $cantidad) {
                $salon = Salon::create(['local_id' => $local->id, 'nombre' => $nombre, 'orden' => $numero]);

                for ($i = 0; $i < $cantidad; $i++) {
                    Mesa::create([
                        'local_id' => $local->id,
                        'salon_id' => $salon->id,
                        'nombre' => (string) $numero++,
                        'capacidad' => 4,
                        'columna' => ($i % 4) * 2 + 1,
                        'fila' => intdiv($i, 4) * 2 + 1,
                    ]);
                }
            }
        });
    }
}
