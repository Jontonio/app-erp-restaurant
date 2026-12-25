<?php

namespace App\Services\Facturacion;

use App\Enums\TipoDocumento;
use App\Exceptions\FacturacionRechazada;
use App\Jobs\EnviarComprobante;
use App\Models\Auditoria;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\Correccion;
use App\Models\DatosFiscales;
use App\Models\EnvioSunat;
use App\Models\Serie;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Emite la nota de crédito de una boleta o factura, con las tasas del comprobante que
 * corrige aunque hoy rijan otras. Se llama dentro de la transacción que bloqueó la venta.
 */
class EmitirNota
{
    public function __construct(private FacturadorElectronico $facturador) {}

    /**
     * Lo que corresponde a unas unidades de cada línea, sin lo ya devuelto en notas anteriores.
     *
     * @param  ?array<int, int>  $cantidades  Unidades por id de línea del comprobante; nulo si es todo lo que queda
     * @return list<ComprobanteItem>
     *
     * @throws FacturacionRechazada
     */
    public function lineas(Comprobante $corregido, ?array $cantidades): array
    {
        $quedan = $this->quedan($corregido);
        $lineas = [];

        foreach ($corregido->items as $item) {
            $unidades = $cantidades === null ? $quedan[$item->id] : (int) ($cantidades[$item->id] ?? 0);

            if ($unidades === 0) {
                continue;
            }

            if ($unidades < 0 || $unidades > $quedan[$item->id]) {
                throw new FacturacionRechazada("De {$item->descripcion} solo se pueden devolver {$quedan[$item->id]}.");
            }

            $antes = $item->cantidad - $quedan[$item->id];
            // Por diferencia de acumulados: al devolver la última unidad, la suma da el importe exacto.
            $neto = bcsub($this->parte($item->neto(), $antes + $unidades, $item->cantidad), $this->parte($item->neto(), $antes, $item->cantidad), 2);
            $base = bcsub($this->parte($item->base, $antes + $unidades, $item->cantidad), $this->parte($item->base, $antes, $item->cantidad), 2);

            if (bccomp($base, '0', 2) <= 0) {
                throw new FacturacionRechazada("{$item->descripcion} tiene un importe demasiado pequeño para devolverlo por partes.");
            }

            $lineas[] = new ComprobanteItem([
                'local_id' => $corregido->local_id,
                'venta_item_id' => $item->venta_item_id,
                'descripcion' => $item->descripcion,
                'cantidad' => $unidades,
                'importe' => $neto,
                'valor' => $base,
                'descuento' => '0.00',
                'base' => $base,
                'impuesto' => bcsub($neto, $base, 2),
            ]);
        }

        return $lineas === [] ? throw new FacturacionRechazada('Indica qué se devuelve.') : $lineas;
    }

    /**
     * Unidades de cada línea que ninguna nota devolvió todavía.
     *
     * @return array<int, int>
     */
    public function quedan(Comprobante $corregido): array
    {
        $devueltas = ComprobanteItem::whereIn('comprobante_id', Correccion::where('comprobante_id', $corregido->id)->whereNotNull('nota_id')->select('nota_id'))
            ->get(['venta_item_id', 'cantidad'])
            ->groupBy('venta_item_id')
            ->map(fn (Collection $lineas): int => $lineas->sum('cantidad'));

        return $corregido->items->mapWithKeys(fn (ComprobanteItem $item): array => [$item->id => $item->cantidad - ($devueltas[$item->venta_item_id] ?? 0)])->all();
    }

    /**
     * @param  list<ComprobanteItem>  $lineas
     */
    public static function total(array $lineas): string
    {
        return array_reduce($lineas, fn (string $suma, ComprobanteItem $linea): string => bcadd($suma, $linea->neto(), 2), '0.00');
    }

    /**
     * @param  list<ComprobanteItem>  $lineas
     * @param  string  $codigoMotivo  Catálogo 09 de SUNAT
     *
     * @throws FacturacionRechazada
     */
    public function handle(Comprobante $corregido, array $lineas, int $cajaId, string $codigoMotivo, string $motivo, User $emite): Comprobante
    {
        $tipo = $corregido->tipo_documento === TipoDocumento::Factura ? TipoDocumento::NotaCreditoFactura : TipoDocumento::NotaCreditoBoleta;
        $datos = DatosFiscales::paraEmitir();
        $serie = Serie::where('caja_id', $cajaId)->where('tipo_documento', $tipo)->where('activo', true)->lockForUpdate()->first()
            ?? throw new FacturacionRechazada("Esta caja no tiene serie de {$tipo->etiqueta()}. Créala en Facturación.");
        $gravado = array_reduce($lineas, fn (string $suma, ComprobanteItem $linea): string => bcadd($suma, $linea->base, 2), '0.00');
        $total = self::total($lineas);

        $nota = new Comprobante([
            ...$corregido->only(['local_id', 'venta_id', 'cliente_tipo', 'cliente_numero', 'cliente_nombre', 'cliente_direccion', 'regimen', 'igv', 'ipm', 'prueba']),
            'serie_id' => $serie->id,
            'user_id' => $emite->id,
            'tipo_documento' => $tipo,
            'serie' => $serie->serie,
            'numero' => $serie->ultimo_numero + 1,
            'emitido_at' => now(),
            'gravado' => $gravado,
            'impuesto' => bcsub($total, $gravado, 2),
            'descuento' => '0.00',
            'total' => $total,
        ]);
        $nota->empresa_id = $corregido->empresa_id;
        $nota->fill($this->facturador->firmarNota($nota, $lineas, $corregido, $codigoMotivo, $motivo, $datos))->save();
        $nota->items()->saveMany($lineas);
        $serie->increment('ultimo_numero');
        EnviarComprobante::dispatch(EnvioSunat::para($nota)->id)->afterCommit();

        Auditoria::registrar('comprobante.emitido', $nota, null, ['codigo' => $nota->codigo(), 'corrige' => $corregido->codigo(), 'total' => $total], $nota->local_id);

        return $nota;
    }

    /**
     * Importe de las primeras unidades de una línea, al céntimo más cercano.
     */
    private function parte(string $importe, int $unidades, int $cantidad): string
    {
        $centimos = (int) bcmul($importe, '100', 0);

        return bcdiv((string) intdiv(2 * $centimos * $unidades + $cantidad, 2 * $cantidad), '100', 2);
    }
}
