<?php

use App\Enums\Permiso;
use App\Livewire\Concerns\EligeLocal;
use App\Services\Facturacion\HojaControl;
use App\Services\Reportes\LibroReporte;
use App\Services\Reportes\ReporteGerencial;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Reportes del dueño: ventas y margen, medios de pago, anulaciones, descuentos,
 * diferencias de caja, mermas y sobrantes, y stock valorizado.
 */
new #[Title('Reportes')] class extends Component
{
    use EligeLocal;

    #[Url]
    public string $desde = '';

    #[Url]
    public string $hasta = '';

    public function mount(): void
    {
        $this->desde = $this->desde ?: today()->startOfMonth()->toDateString();
        $this->hasta = $this->hasta ?: today()->toDateString();
    }

    public function descargar(): ?BinaryFileResponse
    {
        Gate::authorize(Permiso::VerReportes->value);
        $reporte = $this->reporte();
        $soles = LibroReporte::SOLES;
        $fecha = LibroReporte::FECHA;
        $n = LibroReporte::numero(...);
        $f = LibroReporte::fecha(...);
        $hoja = fn (string $titulo, array $columnas, array $filas, Closure $fila): HojaControl => new HojaControl($titulo, $columnas, fn (): Generator => (function () use ($filas, $fila): Generator {
            foreach ($filas as $dato) {
                yield $fila($dato);
            }
        })());
        $resumen = $reporte->resumen();

        return Excel::download(new LibroReporte([
            $hoja('Resumen', ['Concepto' => [36], 'Valor' => [14, $soles]], [
                ['Ventas', $resumen['ventas']], ['Subtotal', $n($resumen['subtotal'])], ['Descuentos', $n($resumen['descuento'])],
                ['Total vendido', $n($resumen['total'])], ['Ventas anuladas', $resumen['anuladas']], ['Total anulado', $n($resumen['anulado'])],
                ['Vendido con costo', $n($resumen['con_costo'])], ['Costo de lo vendido', $n($resumen['costo'])],
                ['Margen %', $resumen['margen'] === null ? null : (float) $resumen['margen']], ['Líneas sin costo', $resumen['sin_costo']],
            ], fn (array $fila): array => $fila),
            $hoja('Por plato', ['Plato' => [36], 'Cantidad' => [10], 'Vendido' => [12, $soles], 'Costo' => [12, $soles], 'Margen' => [12, $soles]], $reporte->porPlato(),
                fn (array $fila): array => [$fila['plato'], $fila['cantidad'], $n($fila['importe']), $n($fila['costo']), $n($fila['margen'])]),
            $hoja('Medios de pago', ['Medio' => [20], 'Operaciones' => [12], 'Monto' => [12, $soles]], $reporte->porMedio(),
                fn (array $fila): array => [$fila['medio'], $fila['operaciones'], $n($fila['monto'])]),
            $hoja('Anulaciones', ['Fecha' => [17, $fecha], 'Qué' => [36], 'Importe' => [12, $soles], 'Motivo' => [36], 'Autorizó' => [20]], $reporte->anulaciones(),
                fn (array $fila): array => [$f($fila['fecha']), $fila['que'], $n($fila['importe']), $fila['motivo'], $fila['autorizo']]),
            $hoja('Descuentos', ['Fecha' => [17, $fecha], 'Venta' => [14], 'Subtotal' => [12, $soles], 'Descuento' => [12, $soles], 'Motivo' => [36], 'Autorizó' => [20]], $reporte->descuentos(),
                fn (array $fila): array => [$f($fila['fecha']), $fila['venta'], $n($fila['subtotal']), $n($fila['descuento']), $fila['motivo'], $fila['autorizo']]),
            $hoja('Caja', ['Cierre' => [17, $fecha], 'Caja' => [16], 'Cajero' => [20], 'Esperado' => [12, $soles], 'Contado' => [12, $soles], 'Diferencia' => [12, $soles]], $reporte->diferenciasDeCaja(),
                fn (array $fila): array => [$f($fila['cierre']), $fila['caja'], $fila['cajero'], $n($fila['esperado']), $n($fila['contado']), $n($fila['diferencia'])]),
            $hoja('Mermas y sobrantes', ['Fecha' => [17, $fecha], 'Artículo' => [28], 'Tipo' => [20], 'Cantidad' => [12], 'Valor' => [12, $soles], 'Motivo' => [36]], $reporte->mermasYSobrantes(),
                fn (array $fila): array => [$f($fila['fecha']), $fila['articulo'], $fila['tipo'], $fila['cantidad'], $n($fila['valor']), $fila['motivo']]),
            $hoja('Stock', ['Insumo' => [28], 'Saldo' => [14], 'Costo unitario' => [14, LibroReporte::COSTO], 'Valor' => [12, $soles], 'Por comprar' => [12]], $reporte->stockValorizado(),
                fn (array $fila): array => [$fila['insumo'], $fila['saldo'], $n($fila['costo']), $n($fila['valor']), $fila['por_comprar'] ? 'Sí' : '']),
        ]), "reportes-{$this->localElegido()->id}-{$this->desde}-{$this->hasta}.xlsx");
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        try {
            $reporte = $this->reporte();
        } catch (ValidationException $e) {
            return ['opcionesLocales' => $this->locales(), 'error' => $e->validator->errors()->first()];
        }

        return [
            'opcionesLocales' => $this->locales(),
            'error' => null,
            'resumen' => $reporte->resumen(),
            'porPlato' => $reporte->porPlato(),
            'porMedio' => $reporte->porMedio(),
            'anulaciones' => $reporte->anulaciones(),
            'descuentos' => $reporte->descuentos(),
            'caja' => $reporte->diferenciasDeCaja(),
            'mermas' => $reporte->mermasYSobrantes(),
            'stock' => $reporte->stockValorizado(),
        ];
    }

    private function reporte(): ReporteGerencial
    {
        $datos = validator(['desde' => $this->desde, 'hasta' => $this->hasta], [
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ])->validate();
        $desde = CarbonImmutable::parse($datos['desde']);
        $hasta = CarbonImmutable::parse($datos['hasta']);

        if ($desde->diffInDays($hasta) > 366) {
            throw ValidationException::withMessages(['hasta' => 'Elige un período de hasta un año.']);
        }

        return new ReporteGerencial($this->localElegido(), $desde, $hasta);
    }
};
?>

<main class="pantalla">
    @php($soles = fn (?string $monto): string => $monto === null ? 'Sin costo' : 'S/ '.number_format((float) $monto, 2))
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="titulo">Reportes</h1>
            <p class="text-tinta-suave">{{ App\Support\Menu::soloApp() ? 'Ventas, medios de pago, anulaciones, descuentos y caja del período.' : 'Ventas, anulaciones, descuentos, caja y stock del período.' }}</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <section class="flex flex-wrap items-end gap-3 tarjeta p-4">
        <label class="flex flex-col gap-1 text-sm font-medium">
            Desde
            <input type="date" wire:model.live="desde" class="control">
        </label>
        <label class="flex flex-col gap-1 text-sm font-medium">
            Hasta
            <input type="date" wire:model.live="hasta" class="control">
        </label>
        <x-boton type="button" wire:click="descargar" wire:loading.attr="disabled" :disabled="$error !== null">Descargar Excel</x-boton>
    </section>

    @if ($error)
        <p class="rounded-lg bg-peligro-suave p-3 text-peligro-fuerte" role="alert">{{ $error }}</p>
    @else
        <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="tarjeta p-4">
                <p class="text-sm text-tinta-suave">Vendido ({{ $resumen['ventas'] }} ventas)</p>
                <p class="cifra">{{ $soles($resumen['total']) }}</p>
            </div>
            <div class="tarjeta p-4">
                <p class="text-sm text-tinta-suave">Descuentos</p>
                <p class="cifra">{{ $soles($resumen['descuento']) }}</p>
            </div>
            <div class="tarjeta p-4">
                <p class="text-sm text-tinta-suave">Anulado ({{ $resumen['anuladas'] }} ventas)</p>
                <p class="cifra">{{ $soles($resumen['anulado']) }}</p>
            </div>
            @unless (App\Support\Menu::soloApp())
            <div class="tarjeta p-4">
                <p class="text-sm text-tinta-suave">Costo y margen</p>
                <p class="cifra">{{ $soles($resumen['costo']) }}{{ $resumen['margen'] !== null ? ' · '.$resumen['margen'].' %' : '' }}</p>
                @if ($resumen['sin_costo'] > 0)
                    <p class="text-sm text-tinta-suave">{{ $resumen['sin_costo'] }} {{ $resumen['sin_costo'] === 1 ? 'línea sin costo' : 'líneas sin costo' }}: no tienen receta o un insumo no tiene precio.</p>
                @endif
            </div>
            @endunless
        </section>

        <div class="grid gap-4 lg:grid-cols-2">
            <x-reporte-tabla titulo="Por plato" :columnas="array_slice(['Plato', 'Cant.', 'Vendido', 'Costo', 'Margen'], 0, App\Support\Menu::soloApp() ? 3 : 5)" :filas="array_map(fn ($f) => array_slice([$f['plato'], $f['cantidad'], $soles($f['importe']), $soles($f['costo']), $f['margen'] === null ? '—' : $soles($f['margen'])], 0, App\Support\Menu::soloApp() ? 3 : 5), $porPlato)" vacio="No hubo ventas." />
            <x-reporte-tabla titulo="Medios de pago" :columnas="['Medio', 'Operaciones', 'Monto']" :filas="array_map(fn ($f) => [$f['medio'], $f['operaciones'], $soles($f['monto'])], $porMedio)" vacio="No hubo pagos." />
            <x-reporte-tabla titulo="Anulaciones" :columnas="['Fecha', 'Qué', 'Importe', 'Motivo', 'Autorizó']" :filas="array_map(fn ($f) => [$f['fecha']->format('d/m H:i'), $f['que'], $soles($f['importe']), $f['motivo'], $f['autorizo']], $anulaciones)" vacio="No hubo anulaciones." />
            <x-reporte-tabla titulo="Descuentos" :columnas="['Fecha', 'Venta', 'Subtotal', 'Descuento', 'Motivo', 'Autorizó']" :filas="array_map(fn ($f) => [$f['fecha']->format('d/m H:i'), $f['venta'], $soles($f['subtotal']), $soles($f['descuento']), $f['motivo'], $f['autorizo']], $descuentos)" vacio="No hubo descuentos." />
            <x-reporte-tabla titulo="Diferencias de caja" :columnas="['Cierre', 'Caja', 'Cajero', 'Esperado', 'Contado', 'Diferencia']" :filas="array_map(fn ($f) => [$f['cierre']->format('d/m H:i'), $f['caja'], $f['cajero'], $soles($f['esperado']), $soles($f['contado']), $soles($f['diferencia'])], $caja)" vacio="No se cerraron turnos." />
            @unless (App\Support\Menu::soloApp())
            <x-reporte-tabla titulo="Mermas y sobrantes" :columnas="['Fecha', 'Artículo', 'Tipo', 'Cantidad', 'Valor', 'Motivo']" :filas="array_map(fn ($f) => [$f['fecha']->format('d/m H:i'), $f['articulo'], $f['tipo'], $f['cantidad'], $soles($f['valor']), $f['motivo']], $mermas)" vacio="No hubo mermas ni ajustes." />
            @endunless
        </div>
        @unless (App\Support\Menu::soloApp())
        <x-reporte-tabla titulo="Stock de insumos ahora" :columnas="['Insumo', 'Saldo', 'Costo unitario', 'Valor', '']" :filas="array_map(fn ($f) => [$f['insumo'], $f['saldo'], $soles($f['costo']), $soles($f['valor']), $f['por_comprar'] ? 'Por comprar' : ''], $stock)" vacio="No hay insumos." />
        @endunless
    @endif
</main>
