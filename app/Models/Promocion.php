<?php

namespace App\Models;

use App\Enums\TipoPromocion;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Rebaja de un local por días, horas y fechas. No se borra, se desactiva.
 */
#[Fillable(['local_id', 'nombre', 'tipo', 'valor', 'dias', 'canales', 'hora_inicio', 'hora_fin', 'desde', 'hasta', 'activo'])]
class Promocion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'promociones';

    protected $attributes = [
        'activo' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoPromocion::class,
            'valor' => 'decimal:2',
            'dias' => 'array',
            'canales' => 'array',
            'desde' => 'date',
            'hasta' => 'date',
            'activo' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<Variante, $this, PromocionVariante>
     */
    public function variantes(): BelongsToMany
    {
        return $this->belongsToMany(Variante::class, 'promocion_variante')->using(PromocionVariante::class);
    }

    /**
     * Tramos en que vale, desde el que está en curso hasta una semana después. El día
     * que cuenta es el del inicio: "viernes de 20:00 a 02:00" incluye la madrugada del sábado.
     *
     * @return list<array{Carbon, Carbon}>
     */
    public function tramos(Carbon $ahora): array
    {
        $tramos = [];

        for ($i = -1; $i <= 7; $i++) {
            $dia = $ahora->copy()->startOfDay()->addDays($i);

            if (! in_array($dia->isoWeekday(), $this->dias, true)
                || ($this->desde !== null && $dia->lt($this->desde))
                || ($this->hasta !== null && $dia->gt($this->hasta))) {
                continue;
            }

            $inicio = $this->hora_inicio === null ? $dia->copy() : $dia->copy()->setTimeFromTimeString($this->hora_inicio);
            $fin = $this->hora_fin === null ? $dia->copy()->addDay() : $dia->copy()->setTimeFromTimeString($this->hora_fin);

            if ($fin->lte($inicio)) {
                $fin->addDay();
            }

            if ($fin->gt($ahora)) {
                $tramos[] = [$inicio, $fin];
            }
        }

        return $tramos;
    }
}
