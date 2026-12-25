<?php

namespace Database\Factories;

use App\Enums\UnidadInsumo;
use App\Models\Empresa;
use App\Models\Insumo;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Insumo>
 */
class InsumoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'empresa_id' => Empresa::factory(),
            'nombre' => fake()->unique()->bothify('Insumo ####'),
            'unidad' => UnidadInsumo::Kilogramo,
        ];
    }
}
