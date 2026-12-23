<?php

namespace App\Models;

use Database\Factories\AdministradorPlataformaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Superadministrador. No pertenece a ninguna empresa y entra por /plataforma.
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class AdministradorPlataforma extends Authenticatable
{
    /** @use HasFactory<AdministradorPlataformaFactory> */
    use HasFactory;

    protected $table = 'administradores_plataforma';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'activo' => 'boolean',
        ];
    }
}
