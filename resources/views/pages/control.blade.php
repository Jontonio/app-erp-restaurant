<?php

use App\Enums\Permiso;
use App\Enums\TipoDocumento;
use App\Exceptions\FacturacionRechazada;
use App\Livewire\Concerns\EligeLocal;
use App\Livewire\Concerns\PideDatosCliente;
use App\Models\Venta;
use App\Services\Facturacion\ControlComprobantes;
use App\Services\Facturacion\ConvertirVenta;
use App\Services\Facturacion\LibroContador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Comprobantes del mes para el administrador y el contador, y ventas que siguen sin boleta.
 */
new #[Title('Comprobantes')] class extends Component
{
    use EligeLocal, PideDatosCliente, WithPagination;

    /** "2026-12" */
    #[Url]
    public string $mes = '';

    /** Suma todos los locales de quien mira. */
    #[Url]
    public bool $todos = false;

    #[Locked]
    public ?int $convertirId = null;

    public function updatedMes(): void
    {
        $this->cancelar();
        $this->resetPage();
    }

    public function updatedLocalId(): void
    {
        $this->updatedMes();
    }

    public function updatedTodos(): void
    {
        $this->updatedMes();
    }

    public function descargar(ControlComprobantes $control): ?BinaryFileResponse
    {
        Gate::authorize(Permiso::GestionarCajas->value);
        [$desde, $hasta] = $this->periodo();
        $empresa = $this->localElegido()->empresa;
        $resumen = $control->resumen($this->elegidos()->modelKeys(), $desde, $hasta);

        if (array_sum($resumen['estados']) + $resumen['sin_convertir'] > LibroContador::MAXIMO_FILAS) {
            $this->addError('excel', 'Son demasiados documentos para un solo Excel. Descárgalo local por local.');

            return null;
        }

        // El Excel se arma entero en memoria: un mes grande no cabe en el límite normal de PHP.
        ini_set('memory_limit', LibroContador::MEMORIA);

        return Excel::download(new LibroContador($control, $empresa, $this->elegidos(), $desde, $hasta), "comprobantes-{$empresa->ruc}-{$desde->format('Y-m')}.xlsx");
    }

    public function empezarConversion(int $ventaId, ControlComprobantes $control): void
    {
        Gate::authorize(Permiso::GestionarCajas->value);
        $venta = $control->sinConvertir($this->elegidos()->modelKeys(), ...$this->periodo())->findOrFail($ventaId);

        $this->cancelar();
        $this->convertirId = $venta->id;
        $this->documento = TipoDocumento::Boleta->value;
    }

    public function convertir(ConvertirVenta $convertir): void
    {
        Gate::authorize(Permiso::GestionarCajas->value);
        $venta = Venta::whereIn('local_id', $this->elegidos()->modelKeys())->findOrFail($this->convertirId);
        $datos = $this->validate($this->reglasDelDocumento());

        try {
            $comprobante = $convertir->handle($venta, TipoDocumento::from($datos['documento']), $this->cliente(), auth()->user());
        } catch (FacturacionRechazada $e) {
            $this->addError('documento', $e->getMessage());

            return;
        }

        $this->cancelar();
        session()->flash('aviso', "{$venta->codigo()} ya tiene la {$comprobante->codigo()}.");
    }

    public function cancelar(): void
    {
        $this->resetErrorBag();
        $this->reset('convertirId', 'clienteNombre', 'clienteDocumento', 'clienteDireccion', 'documento', 'clienteTipo', 'clienteRecordado');
    }

    /**
     * @return array<string, mixed>
     */
    public function with(ControlComprobantes $control): array
    {
        [$desde, $hasta] = $this->periodo();
        $locales = $this->elegidos()->modelKeys();

        return [
            'local' => $this->localElegido(),
            'opcionesLocales' => $this->locales(),
            'desde' => $desde,
            'resumen' => $control->resumen($locales, $desde, $hasta),
            'notas' => $control->sinConvertir($locales, $desde, $hasta)->with('pedido.mesas', 'pedido.mesa')->latest('id')->paginate(20),
            'porConvertir' => $this->convertirId === null ? null : Venta::whereIn('local_id', $locales)->find($this->convertirId),
        ];
    }

    /**
     * @return Collection<int, \App\Models\Local>
     */
    private function elegidos(): Collection
    {
        return $this->todos ? $this->locales() : $this->locales()->only([$this->localElegido()->id]);
    }

    /**
     * El mes escrito, o el actual si no se entiende.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function periodo(): array
    {
        $mes = preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $this->mes) === 1 ? CarbonImmutable::parse("{$this->mes}-01") : CarbonImmutable::today()->startOfMonth();
        $this->mes = $mes->format('Y-m');

        return [$mes, $mes->endOfMonth()];
    }
};
?>

@php($soles = fn ($monto) => ((float) $monto < 0 ? '-' : '').'S/ '.number_format(abs((float) $monto), 2))

<main class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Comprobantes · {{ $todos ? 'todos los locales' : $local->nombre }}</h1>
            <p class="text-stone-600">Lo emitido en {{ $desde->translatedFormat('F \d\e Y') }}, para revisar y mandar al contador.</p>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <label class="flex items-center gap-2 text-sm font-medium">
                Mes
                <input type="month" wire:model.live="mes" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
            </label>
            @if ($opcionesLocales->count() > 1)
                @unless ($todos)
                    <x-selector-local :locales="$opcionesLocales" />
                @endunless
                <label class="flex min-h-11 items-center gap-2 text-sm font-medium">
                    <input type="checkbox" wire:model.live="todos"> Todos los locales
                </label>
            @endif
        </div>
    </div>

    <x-aviso />

    @unless (config('facturacion.produccion'))
        <p class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-amber-900">Son documentos de prueba, sin valor tributario.</p>
    @endunless

    <div class="grid gap-4 md:grid-cols-[3fr_2fr] md:items-start">
        <section class="min-w-0 rounded-xl border border-stone-200 bg-white p-5">
            <h2 class="mb-2 text-lg font-semibold">Ventas con comprobante</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-b border-stone-200 text-stone-600">
                        <tr>
                            <th class="py-2 pr-3 text-left font-medium">Documento</th>
                            <th class="px-3 py-2 text-right font-medium">Cantidad</th>
                            <th class="px-3 py-2 text-right font-medium">Base</th>
                            <th class="px-3 py-2 text-right font-medium">Impuesto</th>
                            <th class="py-2 pl-3 text-right font-medium">Total</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-stone-200">
                        @foreach ($resumen['tipos'] as $tipo => $fila)
                            <tr wire:key="tipo-{{ $tipo }}">
                                <td class="py-2 pr-3">{{ App\Enums\TipoDocumento::from($tipo)->etiqueta() }}</td>
                                <td class="px-3 py-2 text-right">{{ $fila['cuantos'] }}</td>
                                @foreach (['gravado', 'impuesto', 'total'] as $importe)
                                    <td class="whitespace-nowrap py-2 pl-3 text-right">{{ $soles($fila[$importe]) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="border-t border-stone-300 font-semibold">
                        <tr>
                            <td class="py-2 pr-3">Total</td>
                            <td class="px-3 py-2 text-right">{{ array_sum(array_column($resumen['tipos'], 'cuantos')) }}</td>
                            @foreach (['gravado', 'impuesto', 'total'] as $importe)
                                <td class="whitespace-nowrap py-2 pl-3 text-right">{{ $soles($resumen[$importe]) }}</td>
                            @endforeach
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="mt-2 text-sm text-stone-600">Las notas de crédito restan.@if ($resumen['no_suman']) No se suman {{ $resumen['no_suman'] === 1 ? '1 comprobante rechazado, fuera de plazo o dado de baja' : "{$resumen['no_suman']} comprobantes rechazados, fuera de plazo o dados de baja" }}: van en otra hoja del Excel.@endif</p>
            <x-boton type="button" wire:click="descargar" wire:loading.attr="disabled" class="mt-3">Descargar Excel</x-boton>
            @error('excel')
                <p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>
            @enderror
        </section>

        <section class="flex flex-col gap-2 rounded-xl border border-stone-200 bg-white p-5 text-sm">
            <h2 class="text-lg font-semibold">Respuesta de SUNAT</h2>
            @foreach (App\Enums\EstadoSunat::cases() as $estado)
                @php($problema = $resumen['estados'][$estado->value] > 0 && in_array($estado, App\Enums\EstadoSunat::conProblema(), true))
                <p wire:key="estado-{{ $estado->value }}" @class(['flex justify-between', 'font-medium text-red-700' => $problema])><span>{{ $estado->etiqueta() }}</span><span>{{ $resumen['estados'][$estado->value] }}</span></p>
            @endforeach
            <a href="{{ route('sunat', ['local' => $local->id]) }}" class="inline-flex min-h-11 items-center text-amber-800 underline">Ver los envíos de {{ $local->nombre }}</a>
        </section>
    </div>

    @if ($porConvertir)
        <form wire:submit="convertir" class="flex max-w-lg flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Boleta o factura de {{ $porConvertir->codigo() }} · {{ $soles($porConvertir->total) }}</h2>
            <p class="text-sm text-stone-600">Se cobró el {{ $porConvertir->created_at->format('d/m/Y') }}. El comprobante sale con la fecha de hoy y no cambia la caja.</p>
            <x-datos-comprobante :$documento :$clienteTipo :total="$porConvertir->total" :opciones="[App\Enums\TipoDocumento::Boleta, App\Enums\TipoDocumento::Factura]" />
            <div class="flex gap-2">
                <x-boton wire:loading.attr="disabled">Emitir</x-boton>
                <x-boton tipo="secundario" type="button" wire:click="cancelar">Volver</x-boton>
            </div>
        </form>
    @endif

    <section class="rounded-xl border border-stone-200 bg-white p-5">
        <h2 class="text-lg font-semibold">Notas de venta sin boleta ni factura</h2>
        <p class="text-sm text-stone-600">{{ $resumen['sin_convertir'] === 0 ? 'Todas las ventas del mes tienen comprobante.' : "{$resumen['sin_convertir']} por {$soles($resumen['total_sin_convertir'])}. No son comprobantes de pago." }}</p>
        <ul class="flex flex-col divide-y divide-stone-200 text-sm">
            @foreach ($notas as $nota)
                <li wire:key="nota-{{ $nota->id }}" class="flex flex-wrap items-center justify-between gap-3 py-2">
                    <span>
                        <span class="block font-medium">{{ $nota->codigo() }} · {{ $soles($nota->total) }}</span>
                        <span class="block text-stone-600">{{ $nota->created_at->format('d/m/Y H:i') }} · {{ $nota->pedido->destino() }}</span>
                    </span>
                    <button type="button" wire:click="empezarConversion({{ $nota->id }})" class="min-h-11 px-2 text-amber-800 underline">Dar boleta o factura</button>
                </li>
            @endforeach
        </ul>
        {{ $notas->links() }}
    </section>
</main>
