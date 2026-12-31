<?php

namespace App\Services\Facturacion;

use App\Enums\RegimenIgv;
use App\Exceptions\FacturacionRechazada;
use App\Models\RegimenEmpresa;
use App\Models\TasaImpuesto;
use App\Support\Centimos;
use Carbon\CarbonInterface;

/**
 * Tasa que corresponde a la empresa activa en una fecha. Si no hay una cargada, no se
 * emite: es preferible a emitir con una tasa vencida.
 */
class TasaVigente
{
    public function para(CarbonInterface $fecha): TasaImpuesto
    {
        $regimen = $this->regimen($fecha)
            ?? throw new FacturacionRechazada('Falta indicar el régimen de IGV de la empresa.');

        return $this->tasa($regimen->regimen, $fecha)
            ?? throw new FacturacionRechazada("No hay una tasa de IGV cargada para el {$fecha->format('d/m/Y')}. Avisa al administrador de la plataforma.");
    }

    /**
     * Las tasas de hoy en adelante, para que la app móvil no se quede con una vencida.
     *
     * @return list<array{tasa_pb: int, desde: string, hasta: ?string}>
     */
    public function desde(CarbonInterface $fecha): array
    {
        $regimen = $this->regimen($fecha);

        return $regimen === null ? [] : TasaImpuesto::where('regimen', $regimen->regimen)
            ->where(fn ($query) => $query->whereNull('hasta')->orWhere('hasta', '>=', $fecha->toDateString()))
            ->orderBy('desde')
            ->get()
            ->map(fn (TasaImpuesto $tasa): array => [
                'tasa_pb' => Centimos::de($tasa->total()),
                'desde' => $tasa->desde->toDateString(),
                'hasta' => $tasa->hasta?->toDateString(),
            ])
            ->all();
    }

    public function regimen(CarbonInterface $fecha): ?RegimenEmpresa
    {
        return RegimenEmpresa::where('desde', '<=', $fecha->toDateString())->latest('desde')->first();
    }

    private function tasa(RegimenIgv $regimen, CarbonInterface $fecha): ?TasaImpuesto
    {
        return TasaImpuesto::where('regimen', $regimen)
            ->where('desde', '<=', $fecha->toDateString())
            ->where(fn ($query) => $query->whereNull('hasta')->orWhere('hasta', '>=', $fecha->toDateString()))
            ->latest('desde')
            ->first();
    }
}
