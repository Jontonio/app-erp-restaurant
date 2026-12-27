<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Confirmación diaria de un administrador durante el piloto.
 */
#[Fillable(['local_id', 'fecha', 'sin_perdidas', 'observacion', 'user_id'])]
class ControlPiloto extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'controles_piloto';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'sin_perdidas' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
