<?php

use App\Enums\Permiso;
use App\Exceptions\CajaRechazada;
use App\Exceptions\StockRechazado;
use App\Livewire\Concerns\EligeLocal;
use App\Models\CierreDia;
use App\Services\Caja\CierreDelDia;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Cierre del día: turnos y cuentas cerrados, sobrantes decididos y resumen guardado.
 */
new #[Title('Cierre del día')] class extends Component
{
    use EligeLocal;

    /** @var array<int, string> Destino de cada sobrante */
    public array $destinos = [];

    public string $observacion = '';

    public function cerrar(CierreDelDia $cierre): void
    {
        Gate::authorize(Permiso::GestionarCajas->value);
        $datos = $this->validate([
            'destinos' => ['array'],
            'destinos.*' => ['nullable', Rule::in([CierreDelDia::MERMA, CierreDelDia::PERSONAL, CierreDelDia::MANANA])],
            'observacion' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $cierre->cerrar($this->localElegido(), auth()->user(), $this->hoy(), array_filter($datos['destinos']), $datos['observacion'] ?: null);
            $this->reset('destinos', 'observacion');
        } catch (CajaRechazada|StockRechazado $e) {
            $this->addError('cierre', $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $local = $this->localElegido();
        $cerrado = CierreDia::where('local_id', $local->id)->whereDate('fecha', $this->hoy())->with('user')->first();
        $servicio = app(CierreDelDia::class);

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'hoy' => $this->hoy(),
            'cerrado' => $cerrado,
            'pendientes' => $cerrado === null ? $servicio->pendientes($local) : null,
            'resumen' => $cerrado?->resumen ?? $servicio->resumen($local, $this->hoy()),
        ];
    }

    private function hoy(): CarbonImmutable
    {
        return CarbonImmutable::today();
    }
};
?>

@php($soles = fn ($monto) => 'S/ '.number_format((float) $monto, 2))

<main class="mx-auto flex max-w-5xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Cierre del día · {{ $local->nombre }}</h1>
            <p class="text-stone-600">{{ $hoy->translatedFormat('l j \d\e F') }}</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <div class="grid gap-4 md:grid-cols-2 md:items-start">
        @if ($cerrado)
            <section class="flex flex-col gap-1 rounded-xl border border-green-300 bg-green-50 p-5" role="status">
                <h2 class="text-lg font-semibold">Día cerrado</h2>
                <p>Lo cerró {{ $cerrado->user->name }} a las {{ $cerrado->created_at->format('H:i') }}.</p>
                @if ($cerrado->observacion)
                    <p class="text-stone-600">{{ $cerrado->observacion }}</p>
                @endif
            </section>
        @else
            <form wire:submit="cerrar" class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5">
                <h2 class="text-lg font-semibold">Antes de cerrar</h2>

                <div class="flex flex-col gap-1">
                    <p class="font-medium">Turnos de caja</p>
                    @forelse ($pendientes['turnos'] as $turno)
                        <p wire:key="turno-{{ $turno->id }}" class="text-red-700">Abierto: {{ $turno->caja->nombre }} · {{ $turno->user->name }} · <a href="{{ route('caja', ['local' => $local->id, 'turno' => $turno->id]) }}" class="text-amber-800 underline">Contar y cerrar</a></p>
                    @empty
                        <p class="text-green-800">Todos cerrados.</p>
                    @endforelse
                </div>

                <div class="flex flex-col gap-1">
                    <p class="font-medium">Cuentas</p>
                    @forelse ($pendientes['cuentas'] as $cuenta)
                        <p wire:key="cuenta-{{ $cuenta->id }}" class="text-red-700">Sin cobrar: {{ $cuenta->destino() }} · {{ $soles($cuenta->pendiente()) }}</p>
                    @empty
                        <p class="text-green-800">Todas cobradas.</p>
                    @endforelse
                </div>

                <div class="flex flex-col gap-2">
                    <p class="font-medium">Sobrantes de porciones y pollos</p>
                    <p class="text-sm text-stone-600">Haz el conteo físico en <a href="{{ route('stock', ['local' => $local->id]) }}" class="text-amber-800 underline">Stock</a> antes de decidir.</p>
                    @forelse ($pendientes['sobrantes'] as $producto)
                        <label wire:key="sobrante-{{ $producto->id }}" class="flex flex-wrap items-center justify-between gap-2 text-sm">
                            <span><span class="font-medium">{{ $producto->nombre }}</span> · quedan {{ $producto->control_stock->formatear($pendientes['saldos'][$producto->id]) }}</span>
                            <select wire:model="destinos.{{ $producto->id }}" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                                <option value="">Elige…</option>
                                <option value="{{ App\Services\Caja\CierreDelDia::MERMA }}">Merma</option>
                                <option value="{{ App\Services\Caja\CierreDelDia::PERSONAL }}">Comida del personal</option>
                                <option value="{{ App\Services\Caja\CierreDelDia::MANANA }}">Queda para mañana</option>
                            </select>
                        </label>
                    @empty
                        <p class="text-green-800">No sobró nada.</p>
                    @endforelse
                </div>

                <x-campo nombre="observacion" etiqueta="Observación (opcional)" />
                @error('cierre')
                    <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                @enderror
                <x-boton wire:loading.attr="disabled" wire:confirm="¿Cerrar el día? No se puede deshacer.">Cerrar el día</x-boton>
            </form>
        @endif

        <section class="flex flex-col gap-2 rounded-xl border border-stone-200 bg-white p-5 text-sm">
            <h2 class="text-lg font-semibold">Resumen{{ $cerrado ? '' : ' hasta ahora' }}</h2>
            <p class="text-base">{{ $resumen['ventas'] }} ventas · <span class="font-semibold">{{ $soles($resumen['vendido']) }}</span></p>
            @foreach (App\Enums\MedioPago::cases() as $medio)
                <p class="flex justify-between"><span>{{ $medio->etiqueta() }}</span><span>{{ $soles($resumen['por_medio'][$medio->value]) }}</span></p>
            @endforeach
            {{-- Los cierres guardados antes de que hubiera devoluciones no las traen. --}}
            @foreach (App\Enums\MedioPago::cases() as $medio)
                @if ((float) ($resumen['devoluciones'][$medio->value] ?? 0) > 0)
                    <p class="flex justify-between"><span>Devuelto en {{ mb_strtolower($medio->etiqueta()) }}</span><span>-{{ $soles($resumen['devoluciones'][$medio->value]) }}</span></p>
                @endif
            @endforeach
            @if ($resumen['anuladas'] ?? 0)
                <p class="flex justify-between"><span>Notas anuladas ({{ $resumen['anuladas'] }})</span><span>{{ $soles($resumen['monto_anulado']) }}</span></p>
            @endif
            <p class="flex justify-between"><span>Descuentos</span><span>{{ $soles($resumen['descuentos']) }}</span></p>

            @if ($resumen['sin_convertir'] ?? [])
                <p class="mt-2 font-medium">Notas de venta sin boleta ni factura ({{ count($resumen['sin_convertir']) }})</p>
                @foreach ($resumen['sin_convertir'] as $nota)
                    <p wire:key="nota-{{ $nota['codigo'] }}" class="flex justify-between"><span>{{ $nota['codigo'] }}</span><span>{{ $soles($nota['total']) }}</span></p>
                @endforeach
                <p class="text-stone-600">No son comprobantes de pago. Conviértelas en <a href="{{ route('control', ['local' => $local->id]) }}" class="text-amber-800 underline">Comprobantes</a>.</p>
            @endif

            <p class="mt-2 font-medium">Turnos cerrados</p>
            @forelse ($resumen['turnos'] as $turno)
                <p class="flex justify-between gap-2">
                    <span>{{ $turno['caja'] }} · {{ $turno['cajero'] }}</span>
                    <span @class(['text-red-700' => (float) $turno['diferencia'] !== 0.0])>{{ (float) $turno['diferencia'] === 0.0 ? 'Cuadra' : ((float) $turno['diferencia'] > 0 ? 'Sobra ' : 'Falta ').$soles(abs((float) $turno['diferencia'])) }}</span>
                </p>
            @empty
                <p class="text-stone-600">Ninguno todavía.</p>
            @endforelse

            @if ($resumen['mermas'])
                <p class="mt-2 font-medium">Mermas y comida del personal</p>
                @foreach ($resumen['mermas'] as $merma)
                    <p class="flex justify-between"><span>{{ $merma['producto'] }}</span><span>{{ $merma['cantidad'] }}</span></p>
                @endforeach
            @endif
        </section>
    </div>
</main>
