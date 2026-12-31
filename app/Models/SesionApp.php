<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ingreso de una persona en la app móvil de un equipo vinculado. Solo se guarda el hash de su token.
 */
#[Fillable(['dispositivo_id', 'user_id', 'token_hash', 'vence_at'])]
#[Hidden(['token_hash'])]
class SesionApp extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'sesiones_app';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['vence_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Dispositivo, $this>
     */
    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
