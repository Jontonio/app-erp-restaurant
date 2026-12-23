<?php

namespace Database\Factories;

use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Crea el equipo con el token "token-{nombre}"; usa enLocal() para elegir su local.
 *
 * @extends Factory<Dispositivo>
 */
class DispositivoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => fake()->unique()->bothify('Tableta ####'),
            'token_hash' => fn (array $atributos): string => Dispositivo::hashDeToken("token-{$atributos['nombre']}"),
        ];
    }

    public function enLocal(Local $local): static
    {
        return $this->state([
            'empresa_id' => $local->empresa_id,
            'local_id' => $local->id,
            'vinculado_por' => User::factory()->state(['empresa_id' => $local->empresa_id]),
        ]);
    }

    public function revocado(): static
    {
        return $this->state(['revocado_at' => now()]);
    }
}
