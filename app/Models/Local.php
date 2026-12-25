<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Database\Factories\LocalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['nombre', 'direccion', 'codigo_sunat', 'activo', 'bloquear_sin_insumos'])]
#[Hidden(['impresion_token_hash'])]
class Local extends Model
{
    /** @use HasFactory<LocalFactory> */
    use HasFactory, PerteneceAEmpresa;

    protected $table = 'locales';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version_carta' => 'integer',
            'activo' => 'boolean',
            'bloquear_sin_insumos' => 'boolean',
            'impresion_vista_at' => 'datetime',
        ];
    }

    /**
     * El incremento bloquea la fila del local hasta terminar la transacción, así dos
     * pedidos no reciben el mismo número.
     */
    public static function tomarNumeroDePedido(int $localId): int
    {
        self::whereKey($localId)->increment('ultimo_pedido');

        return (int) self::whereKey($localId)->value('ultimo_pedido');
    }

    /**
     * @return BelongsToMany<User, $this, LocalUser>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->using(LocalUser::class);
    }
}
