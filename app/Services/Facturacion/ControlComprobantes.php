<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoSunat;
use App\Enums\TipoCorreccion;
use App\Enums\TipoDocumento;
use App\Models\Comprobante;
use App\Models\Venta;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Comprobantes de un período: cuáles suman en las ventas, qué dijo SUNAT de cada uno y qué
 * ventas siguen como nota de venta. Un servidor en producción no cuenta los de prueba.
 */
class ControlComprobantes
{
    /** Lo que usa el control, sin el XML. */
    private const COLUMNAS = [...Comprobante::PARA_RESUMEN, 'cliente_nombre', 'venta_id'];

    /**
     * Los que valen o pueden valer: aceptados, por enviar y por revisar. Uno con la baja
     * pedida sigue aquí hasta que SUNAT la acepte.
     *
     * @param  list<int>  $locales
     * @return Builder<Comprobante>
     */
    public function suman(array $locales, CarbonImmutable $desde, CarbonImmutable $hasta): Builder
    {
        return $this->delPeriodo($locales, $desde, $hasta)
            ->whereDoesntHave('envioSunat', $this->sinValor(...))
            ->whereDoesntHave('correcciones', $this->bajaAceptada(...));
    }

    /**
     * Rechazados, fuera de plazo y dados de baja.
     *
     * @param  list<int>  $locales
     * @return Builder<Comprobante>
     */
    public function noSuman(array $locales, CarbonImmutable $desde, CarbonImmutable $hasta): Builder
    {
        return $this->delPeriodo($locales, $desde, $hasta)
            ->where(fn (Builder $query) => $query
                ->whereHas('envioSunat', $this->sinValor(...))
                ->orWhereHas('correcciones', $this->bajaAceptada(...)));
    }

    /**
     * Ventas cobradas sin boleta ni factura. Una devuelta ya no necesita comprobante.
     *
     * @param  list<int>  $locales
     * @return Builder<Venta>
     */
    public function sinConvertir(array $locales, CarbonImmutable $desde, CarbonImmutable $hasta): Builder
    {
        return Venta::vigentes()
            ->whereIn('local_id', $locales)
            ->whereBetween('created_at', [$desde, $hasta])
            ->where('total', '>', 0)
            ->where('devuelto', 0)
            ->doesntHave('comprobante');
    }

    /**
     * Las notas de crédito restan.
     *
     * @param  list<int>  $locales
     * @return array{tipos: array<string, array{cuantos: int, gravado: string, impuesto: string, total: string}>, gravado: string, impuesto: string, total: string, no_suman: int, estados: array<string, int>, sin_convertir: int, total_sin_convertir: string}
     */
    public function resumen(array $locales, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $porTipo = $this->suman($locales, $desde, $hasta)->toBase()
            ->select('tipo_documento')
            ->selectRaw('count(*) as cuantos, sum(gravado) as gravado, sum(impuesto) as impuesto, sum(total) as total')
            ->groupBy('tipo_documento')
            ->get()
            ->keyBy('tipo_documento');
        $resumen = ['tipos' => [], 'gravado' => '0.00', 'impuesto' => '0.00', 'total' => '0.00'];

        foreach (TipoDocumento::electronicos() as $tipo) {
            $fila = $porTipo->get($tipo->value);
            $signo = $tipo->esNotaCredito() ? '-1' : '1';
            $resumen['tipos'][$tipo->value]['cuantos'] = (int) ($fila->cuantos ?? 0);

            foreach (['gravado', 'impuesto', 'total'] as $importe) {
                $suma = bcmul((string) ($fila->{$importe} ?? '0'), $signo, 2);
                $resumen['tipos'][$tipo->value][$importe] = $suma;
                $resumen[$importe] = bcadd($resumen[$importe], $suma, 2);
            }
        }

        $estados = $this->delPeriodo($locales, $desde, $hasta)->toBase()
            ->join('envios_sunat', 'envios_sunat.comprobante_id', '=', 'comprobantes.id')
            ->select('envios_sunat.estado')
            ->selectRaw('count(*) as cuantos')
            ->groupBy('envios_sunat.estado')
            ->pluck('cuantos', 'estado');
        $sinConvertir = $this->sinConvertir($locales, $desde, $hasta)->toBase()->selectRaw('count(*) as cuantas, sum(total) as total')->first();

        return [
            ...$resumen,
            'no_suman' => $this->noSuman($locales, $desde, $hasta)->count(),
            'estados' => collect(EstadoSunat::cases())->mapWithKeys(fn (EstadoSunat $estado): array => [$estado->value => (int) $estados->get($estado->value, 0)])->all(),
            'sin_convertir' => (int) $sinConvertir->cuantas,
            'total_sin_convertir' => bcadd((string) ($sinConvertir->total ?? '0'), '0', 2),
        ];
    }

    /**
     * @param  list<int>  $locales
     * @return Builder<Comprobante>
     */
    private function delPeriodo(array $locales, CarbonImmutable $desde, CarbonImmutable $hasta): Builder
    {
        return Comprobante::select(array_map(fn (string $columna): string => "comprobantes.{$columna}", self::COLUMNAS))
            ->whereIn('comprobantes.local_id', $locales)
            ->whereBetween('comprobantes.emitido_at', [$desde, $hasta])
            ->where('comprobantes.prueba', ! config('facturacion.produccion'));
    }

    private function sinValor(Builder $envio): void
    {
        $envio->whereIn('estado', [EstadoSunat::Rechazado, EstadoSunat::Vencido]);
    }

    private function bajaAceptada(Builder $correccion): void
    {
        $correccion->where('tipo', TipoCorreccion::Baja)->where('estado', EstadoSunat::Aceptado);
    }
}
