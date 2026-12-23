<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Database\Factories\DispositivoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tableta o computadora vinculada a un local. Solo se guarda el hash de su token.
 */
#[Fillable(['local_id', 'nombre'])]
#[Hidden(['token_hash'])]
class Dispositivo extends Model
{
    /** @use HasFactory<DispositivoFactory> */
    use HasFactory, PerteneceAEmpresa;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ultimo_acceso_at' => 'datetime',
            'revocado_at' => 'datetime',
        ];
    }

    public static function hashDeToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return BelongsTo<Local, $this>
     */
    public function local(): BelongsTo
    {
        return $this->belongsTo(Local::class);
    }

    #[Scope]
    protected function vigente(Builder $query): void
    {
        $query->whereNull('revocado_at');
    }
}
