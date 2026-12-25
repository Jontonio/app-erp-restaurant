<?php

namespace App\Models;

use App\Enums\TipoDocumento;
use App\Exceptions\CajaRechazada;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Serie de un tipo de documento, por local y por caja, con su último correlativo.
 */
#[Fillable(['local_id', 'caja_id', 'tipo_documento', 'serie', 'activo'])]
class Serie extends Model
{
    use PerteneceAEmpresa;

    protected $attributes = [
        'ultimo_numero' => 0,
        'activo' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo_documento' => TipoDocumento::class,
            'ultimo_numero' => 'integer',
            'numero_inicial' => 'integer',
            'activo' => 'boolean',
        ];
    }

    /**
     * Le da a la caja el primer nombre libre en la empresa: NV01, B001, F001... Quien
     * llama debe tener abierta una transacción.
     */
    public static function siguiente(Caja $caja, TipoDocumento $tipo): self
    {
        $usadas = self::where('tipo_documento', $tipo)->lockForUpdate()->pluck('serie')->flip();
        $cifras = 4 - strlen($tipo->prefijo());

        for ($numero = 1; $numero < 10 ** $cifras; $numero++) {
            $nombre = $tipo->prefijo().str_pad((string) $numero, $cifras, '0', STR_PAD_LEFT);

            if (! $usadas->has($nombre)) {
                return self::create(['local_id' => $caja->local_id, 'caja_id' => $caja->id, 'tipo_documento' => $tipo, 'serie' => $nombre]);
            }
        }

        throw new CajaRechazada('La empresa ya usa todas las series de este documento.');
    }

    /**
     * Ya numeró algún documento en este sistema.
     */
    public function usada(): bool
    {
        return $this->ultimo_numero !== $this->numero_inicial;
    }
}
