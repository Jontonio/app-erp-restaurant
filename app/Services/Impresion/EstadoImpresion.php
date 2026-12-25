<?php

namespace App\Services\Impresion;

use App\Enums\EstadoTrabajo;
use App\Models\Impresora;
use App\Models\Local;
use App\Models\TrabajoImpresion;

/**
 * Qué imprime un local y si algo necesita que una persona lo mire.
 */
class EstadoImpresion
{
    /** Un ticket que espera más que esto ya se nota en el servicio. */
    private const SEGUNDOS_DE_ESPERA = 30;

    public function __construct(private VinculoImpresion $vinculo) {}

    /**
     * @return array{precuentas: bool, notas_venta: bool, problema: ?string}
     */
    public function de(Local $local): array
    {
        $impresoras = Impresora::where('local_id', $local->id)->where('activo', true)->get();
        $porRevisar = TrabajoImpresion::where('local_id', $local->id)->where('estado', EstadoTrabajo::Revisar)->count();
        $atrasados = TrabajoImpresion::where('local_id', $local->id)
            ->whereIn('estado', [EstadoTrabajo::Pendiente, EstadoTrabajo::Enviado])
            ->where('created_at', '<', now()->subSeconds(self::SEGUNDOS_DE_ESPERA))
            ->count();

        return [
            'precuentas' => $impresoras->contains('precuentas', true),
            'notas_venta' => $impresoras->contains('notas_venta', true),
            'problema' => match (true) {
                $porRevisar > 0 => "Tickets por revisar: {$porRevisar}. No se sabe si salieron completos.",
                $atrasados > 0 && ! $this->vinculo->estaActivo($local) => "Tickets sin imprimir: {$atrasados}. El programa de impresión de la PC está cerrado o sin conexión.",
                $atrasados > 0 => "Tickets sin imprimir: {$atrasados}. Revisa la ticketera.",
                default => null,
            },
        ];
    }
}
