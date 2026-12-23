<?php

namespace Database\Factories;

use App\Enums\EstadoEmpresa;
use App\Enums\Rubro;
use App\Models\Empresa;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Empresa>
 */
class EmpresaFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ruc' => fake()->unique()->numerify('20#########'),
            'razon_social' => fake()->company(),
            'rubro' => Rubro::Polleria,
            'estado' => EstadoEmpresa::Activa,
        ];
    }

    public function suspendida(): static
    {
        return $this->state(['estado' => EstadoEmpresa::Suspendida]);
    }
}
