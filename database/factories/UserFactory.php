<?php

namespace Database\Factories;

use App\Enums\Rol;
use App\Models\Empresa;
use App\Models\Local;
use App\Models\User;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'empresa_id' => Empresa::factory(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Usuario con rol, asignado a los locales dados. Requiere RolSeeder.
     */
    public function conRol(Rol $rol, Local ...$locales): static
    {
        return $this
            ->state($rol->entraConPin() ? ['email' => null, 'password' => null, 'pin' => '1234'] : [])
            ->when($locales !== [], fn (self $factory) => $factory->state(['empresa_id' => $locales[0]->empresa_id]))
            ->afterCreating(function (User $user) use ($rol, $locales): void {
                app(EmpresaActual::class)->ejecutarComo($user->empresa, function () use ($user, $rol, $locales): void {
                    $user->assignRole($rol);
                    $user->locales()->attach(array_column($locales, 'id'));
                });
                $user->unsetRelations();
            });
    }

    public function inactivo(): static
    {
        return $this->state(['activo' => false]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
