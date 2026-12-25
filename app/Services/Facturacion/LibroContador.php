<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoSunat;
use App\Enums\TipoCorreccion;
use App\Enums\TipoDocumento;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Local;
use App\Models\Venta;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * Excel mensual para el contador: un resumen, los comprobantes que suman, los que no y las
 * notas de venta sin convertir. Los importes salen con dos decimales exactos.
 */
class LibroContador implements Export, WithMultipleSheets
{
    private const SOLES = '#,##0.00';

    private const FECHA = 'dd/mm/yyyy';

    private const LOTE = 500;

    /** Con esta cantidad el Excel usa unos 350 MB. */
    public const MAXIMO_FILAS = 20000;

    public const MEMORIA = '512M';

    /**
     * @param  Collection<int, Local>  $locales
     */
    public function __construct(
        private ControlComprobantes $control,
        private Empresa $empresa,
        private Collection $locales,
        private CarbonImmutable $desde,
        private CarbonImmutable $hasta,
    ) {}

    /**
     * @return list<HojaControl>
     */
    public function sheets(): array
    {
        $periodo = [$this->locales->modelKeys(), $this->desde, $this->hasta];
        $comprobantes = [
            'Local' => [18], 'Fecha' => [12, self::FECHA], 'Tipo' => [16], 'Código SUNAT' => [13], 'Serie' => [8], 'Número' => [10],
            'Doc. cliente (código)' => [20], 'N.º doc. cliente' => [16], 'Cliente' => [36], 'Tasa %' => [8, '0.00'],
            'Base imponible' => [15, self::SOLES], 'IGV e IPM' => [12, self::SOLES], 'Total' => [12, self::SOLES],
            'SUNAT' => [15], 'Observación' => [38], 'Modifica a' => [14], 'Fecha del que modifica' => [21, self::FECHA],
        ];

        return [
            new HojaControl('Resumen', ['Concepto' => [44], 'Cantidad' => [11], 'Base imponible' => [15, self::SOLES], 'IGV e IPM' => [12, self::SOLES], 'Total' => [14, self::SOLES]], $this->resumen(...)),
            new HojaControl('Comprobantes', $comprobantes, fn (): Generator => $this->comprobantes($this->control->suman(...$periodo))),
            new HojaControl('No suman', $comprobantes, fn (): Generator => $this->comprobantes($this->control->noSuman(...$periodo))),
            new HojaControl('Notas de venta', ['Local' => [18], 'Fecha' => [12, self::FECHA], 'Nota de venta' => [16], 'Cliente' => [36], 'Total' => [12, self::SOLES]], $this->notasDeVenta(...)),
        ];
    }

    /**
     * @return Generator<list<string|int|float|null>>
     */
    private function resumen(): Generator
    {
        $resumen = $this->control->resumen($this->locales->modelKeys(), $this->desde, $this->hasta);

        yield ["{$this->empresa->razon_social} · RUC {$this->empresa->ruc}"];
        yield ["Del {$this->desde->format('d/m/Y')} al {$this->hasta->format('d/m/Y')} · {$this->locales->pluck('nombre')->join(', ')}"];

        if (! config('facturacion.produccion')) {
            yield ['DOCUMENTOS DE PRUEBA, SIN VALOR TRIBUTARIO'];
        }

        foreach ($resumen['tipos'] as $tipo => $fila) {
            yield [TipoDocumento::from($tipo)->etiqueta(), $fila['cuantos'], (float) $fila['gravado'], (float) $fila['impuesto'], (float) $fila['total']];
        }

        yield ['TOTAL (las notas de crédito restan)', array_sum(array_column($resumen['tipos'], 'cuantos')), (float) $resumen['gravado'], (float) $resumen['impuesto'], (float) $resumen['total']];
        yield [];

        foreach ($resumen['estados'] as $estado => $cuantos) {
            yield ['SUNAT: '.EstadoSunat::from($estado)->etiqueta(), $cuantos];
        }

        yield ['Rechazados, fuera de plazo o dados de baja (no suman)', $resumen['no_suman']];
        yield ['Notas de venta sin boleta ni factura (no suman)', $resumen['sin_convertir'], null, null, (float) $resumen['total_sin_convertir']];
    }

    /**
     * @param  Builder<Comprobante>  $comprobantes
     * @return Generator<list<string|int|float|null>>
     */
    private function comprobantes(Builder $comprobantes): Generator
    {
        $nombres = $this->locales->pluck('nombre', 'id');
        $consulta = $comprobantes->with([
            'envioSunat:id,empresa_id,comprobante_id,estado,mensaje',
            'correcciones:id,empresa_id,comprobante_id,tipo,anula,nota_id,reemplazo_id,estado',
            'correcciones.nota:id,empresa_id,serie,numero',
            'correcciones.reemplazo:id,empresa_id,serie,numero',
            'origen:id,empresa_id,nota_id,comprobante_id',
            'origen.comprobante:id,empresa_id,serie,numero,emitido_at',
        ]);

        foreach ($consulta->lazyById(self::LOTE, 'comprobantes.id', 'id') as $comprobante) {
            $signo = $comprobante->tipo_documento->esNotaCredito() ? '-1' : '1';
            $modifica = $comprobante->origen?->comprobante;

            yield [
                $nombres[$comprobante->local_id],
                $this->fecha($comprobante->emitido_at),
                $comprobante->tipo_documento->nombreCorto(),
                $comprobante->tipo_documento->codigoSunat(),
                $comprobante->serie,
                $comprobante->numero,
                $comprobante->cliente_tipo->value,
                $comprobante->cliente_numero,
                $comprobante->cliente_nombre,
                (float) $comprobante->tasa(),
                (float) bcmul($comprobante->gravado, $signo, 2),
                (float) bcmul($comprobante->impuesto, $signo, 2),
                (float) bcmul($comprobante->total, $signo, 2),
                $comprobante->envioSunat?->estado->etiqueta() ?? 'Sin envío',
                $this->observacion($comprobante),
                $modifica?->codigo(),
                $modifica === null ? null : $this->fecha($modifica->emitido_at),
            ];
        }
    }

    private function observacion(Comprobante $comprobante): ?string
    {
        $notas = [];

        foreach ($comprobante->correcciones as $correccion) {
            $notas[] = match ($correccion->tipo) {
                TipoCorreccion::NotaCredito => ($correccion->anula ? 'Anulado' : 'Corregido')." con {$correccion->nota->codigo()}",
                TipoCorreccion::Baja => "Baja: {$correccion->estado->etiqueta()}",
                TipoCorreccion::SinEfecto => 'Sin efecto',
            };

            if ($correccion->reemplazo !== null) {
                $notas[] = "Lo reemplaza {$correccion->reemplazo->codigo()}";
            }
        }

        if (in_array($comprobante->envioSunat?->estado, EstadoSunat::conProblema(), true)) {
            $notas[] = $comprobante->envioSunat->mensaje;
        }

        return implode('. ', array_filter($notas)) ?: null;
    }

    /**
     * @return Generator<list<string|int|float|null>>
     */
    private function notasDeVenta(): Generator
    {
        $nombres = $this->locales->pluck('nombre', 'id');

        /** @var Venta $venta */
        foreach ($this->control->sinConvertir($this->locales->modelKeys(), $this->desde, $this->hasta)->lazyById(self::LOTE) as $venta) {
            yield [$nombres[$venta->local_id], $this->fecha($venta->created_at), $venta->codigo(), $venta->cliente_nombre, (float) $venta->total];
        }
    }

    private function fecha(\DateTimeInterface $fecha): float
    {
        return (float) Date::PHPToExcel($fecha->format('Y-m-d'));
    }
}
