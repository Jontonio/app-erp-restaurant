<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Registro inalterable: la base de datos rechaza editarlo o borrarlo.
 */
#[Fillable(['local_id', 'user_id', 'accion', 'sujeto_tipo', 'sujeto_id', 'antes', 'despues'])]
class Auditoria extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'auditoria';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'antes' => 'array',
            'despues' => 'array',
        ];
    }

    /**
     * @param  array<string, mixed>|null  $antes
     * @param  array<string, mixed>|null  $despues
     */
    public static function registrar(string $accion, Model $sujeto, ?array $antes, ?array $despues, ?int $localId = null): self
    {
        return self::create([
            'local_id' => $localId,
            'user_id' => auth('web')->id(),
            'accion' => $accion,
            'sujeto_tipo' => $sujeto->getTable(),
            'sujeto_id' => $sujeto->getKey(),
            'antes' => $antes,
            'despues' => $despues,
        ]);
    }
}
