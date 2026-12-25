<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoSunat;
use App\Models\Correccion;
use App\Models\EnvioSunat;
use App\Models\Local;
use Illuminate\Support\Carbon;

/**
 * Lo que alguien del local tiene que saber antes de que venza un plazo.
 */
class AvisosSunat
{
    /** Avisa desde dos días antes del último. */
    private const DIAS_ANTES = 2;

    /** Los problemas ya vistos dejan de avisar en Caja; siguen en la lista de SUNAT. */
    private const DIAS_CON_AVISO = 7;

    /** Lo pendiente sale en minutos: más atraso indica que el envío automático está apagado. */
    private const MINUTOS_DE_ATRASO = 15;

    /**
     * @return array{por_vencer: int, vence: ?Carbon, con_problema: int, detenido: bool}
     */
    public function del(Local $local): array
    {
        $pendientes = fn () => EnvioSunat::where('local_id', $local->id)->where('estado', EstadoSunat::Pendiente);
        // La factura vence al tercer día: recién emitida no es motivo de aviso.
        $porVencer = $pendientes()->where('vence_at', '<=', now()->addDays(self::DIAS_ANTES)->endOfDay());

        $bajas = Correccion::where('local_id', $local->id);
        $bajasPorVencer = (clone $bajas)->where('estado', EstadoSunat::Pendiente)->where('vence_at', '<=', now()->addDays(self::DIAS_ANTES)->endOfDay());

        return [
            'por_vencer' => (clone $porVencer)->count() + (clone $bajasPorVencer)->count(),
            'vence' => collect([$porVencer->orderBy('vence_at')->first(['id', 'vence_at']), $bajasPorVencer->orderBy('vence_at')->first(['id', 'vence_at'])])->pluck('vence_at')->filter()->min(),
            'con_problema' => collect([EnvioSunat::where('local_id', $local->id), $bajas])->sum(fn ($consulta): int => $consulta
                ->whereIn('estado', EstadoSunat::conProblema())
                ->where('respondido_at', '>=', now()->subDays(self::DIAS_CON_AVISO))
                ->count()),
            'detenido' => $pendientes()
                ->when(! EnviarASunat::permitido(false), fn ($query) => $query->where('prueba', true))
                ->whereNull('resumen_id')
                ->where('proximo_at', '<', now()->subMinutes(self::MINUTOS_DE_ATRASO))
                ->exists(),
        ];
    }
}
