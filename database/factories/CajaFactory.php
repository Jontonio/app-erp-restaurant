<?php

namespace Database\Factories;

use App\Models\Caja;
use App\Models\Local;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Crear las cajas con App\Services\Caja\GestionCajas, que además les da su serie.
 * Esta factory sirve para pruebas que no cobran.
 *
 * @extends Factory<Caja>
 */
class CajaFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => fake()->unique()->numerify('Caja ###'),
        ];
    }

    public function enLocal(Local $local): static
    {
        return $this->state(['empresa_id' => $local->empresa_id, 'local_id' => $local->id]);
    }
}
