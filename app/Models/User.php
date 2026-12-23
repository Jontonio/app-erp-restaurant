<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Rol;
use App\Models\Concerns\PerteneceAEmpresa;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'pin', 'activo'])]
#[Hidden(['password', 'pin', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, PerteneceAEmpresa;

    protected $attributes = [
        'activo' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'pin' => 'hashed',
            'activo' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<Local, $this, LocalUser>
     */
    public function locales(): BelongsToMany
    {
        return $this->belongsToMany(Local::class)->using(LocalUser::class);
    }

    /**
     * Cada usuario tiene un solo rol dentro de su empresa.
     */
    public function rol(): ?Rol
    {
        return Rol::tryFrom((string) $this->roles->first()?->name);
    }

    /**
     * El dueño accede a todos los locales de su empresa; los demás, a los asignados.
     *
     * @return Builder<Local>
     */
    public function localesAccesibles(): Builder
    {
        if ($this->rol() === Rol::Dueno) {
            return Local::query();
        }

        return Local::query()->whereHas('users', fn (Builder $query) => $query->whereKey($this->getKey()));
    }

    public function accedeATodosLosLocales(): bool
    {
        return Local::query()->whereKeyNot($this->localesAccesibles()->pluck('id')->all())->doesntExist();
    }

    public function trabajaEn(int $localId): bool
    {
        return $this->localesAccesibles()->whereKey($localId)->exists();
    }
}
