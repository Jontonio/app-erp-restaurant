<?php

use App\Enums\Permiso;
use App\Exceptions\PilotoRechazado;
use App\Livewire\Concerns\EligeLocal;
use App\Models\ControlPiloto;
use App\Services\Piloto\AvancePiloto;
use App\Services\Piloto\RevisarDia;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Control del piloto: qué no coincide en un día, la confirmación del administrador y los
 * días seguidos sin pérdidas.
 */
new #[Title('Control del piloto')] class extends Component
{
    use EligeLocal;

    #[Url]
    public string $fecha = '';

    public string $perdidas = '';

    public string $observacion = '';

    public function mount(): void
    {
        $this->fecha = $this->dia()->toDateString();
        $this->cargar();
    }

    public function updatedFecha(): void
    {
        $this->cargar();
    }

    public function updatedLocalId(): void
    {
        $this->cargar();
    }

    public function confirmar(AvancePiloto $avance): void
    {
        Gate::authorize(Permiso::GestionarCajas->value);
        $datos = $this->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'perdidas' => ['required', 'in:no,si'],
            'observacion' => ['nullable', 'string', 'max:500'],
        ], ['perdidas.required' => 'Indica si se perdió algo.']);

        try {
            $avance->confirmar($this->localElegido(), auth()->user(), $this->dia(), $datos['perdidas'] === 'no', $datos['observacion']);
            session()->flash('aviso', 'Día confirmado.');
        } catch (PilotoRechazado $e) {
            $this->addError('perdidas', $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(RevisarDia $revisar, AvancePiloto $avance): array
    {
        $local = $this->localElegido();

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'dia' => $this->dia(),
            'huboServicio' => $revisar->huboServicio($local, $this->dia()),
            'revision' => $revisar->handle($local, $this->dia()),
            'avance' => $avance->de($local),
        ];
    }

    private function cargar(): void
    {
        $control = ControlPiloto::where('local_id', $this->localElegido()->id)->whereDate('fecha', $this->dia())->first();
        $this->perdidas = $control === null ? '' : ($control->sin_perdidas ? 'no' : 'si');
        $this->observacion = (string) $control?->observacion;
        $this->resetErrorBag();
    }

    /**
     * La fecha llega del navegador: si no sirve, hoy.
     */
    private function dia(): CarbonImmutable
    {
        return CarbonImmutable::canBeCreatedFromFormat($this->fecha, 'Y-m-d')
            ? CarbonImmutable::createFromFormat('Y-m-d', $this->fecha)->startOfDay()
            : CarbonImmutable::today();
    }
};
?>

<main class="mx-auto flex max-w-5xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Control del piloto · {{ $local->nombre }}</h1>
            <p class="text-stone-600">{{ $dia->translatedFormat('l j \d\e F') }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-4">
            <x-selector-local :locales="$opcionesLocales" />
            <label class="flex items-center gap-2 text-sm font-medium">
                Día
                <input type="date" wire:model.live="fecha" max="{{ today()->toDateString() }}" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
            </label>
        </div>
    </div>

    <x-aviso />

    <div class="grid gap-4 md:grid-cols-2 md:items-start">
        <section class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Lo que llegó al servidor</h2>
            <p class="text-sm text-stone-600">{{ $revision['pedidos'] }} pedidos · {{ $revision['ventas'] }} ventas · {{ $revision['comprobantes'] }} comprobantes</p>

            @forelse ($revision['hallazgos'] as $hallazgo)
                <div wire:key="hallazgo-{{ $loop->index }}" @class(['rounded-lg border px-4 py-3 text-sm', 'border-red-300 bg-red-50 text-red-900' => $hallazgo->grave, 'border-amber-400 bg-amber-100' => ! $hallazgo->grave])>
                    <p class="font-medium">{{ $hallazgo->tema }} · {{ $hallazgo->grave ? 'No coincide' : 'Para revisar' }}</p>
                    <p>{{ $hallazgo->texto }}</p>
                </div>
            @empty
                <p class="text-green-800">{{ $huboServicio ? 'Todo coincide.' : 'Ese día no hubo servicio.' }}</p>
            @endforelse
        </section>

        <div class="flex flex-col gap-4">
            @if ($huboServicio)
                <form wire:submit="confirmar" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                    <h2 class="text-lg font-semibold">Lo que pasó en el salón</h2>
                    <p class="text-sm text-stone-600">Pregunta a mozos, cocina y caja. El sistema no puede saber de un pedido que nunca le llegó.</p>
                    <fieldset class="flex flex-col gap-1">
                        <legend class="text-sm font-medium">¿Se perdió algún pedido o comprobante?</legend>
                        <label class="flex min-h-11 items-center gap-2"><input type="radio" wire:model="perdidas" value="no"> No se perdió nada</label>
                        <label class="flex min-h-11 items-center gap-2"><input type="radio" wire:model="perdidas" value="si"> Sí se perdió algo</label>
                        @error('perdidas')
                            <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                        @enderror
                    </fieldset>
                    <x-campo nombre="observacion" etiqueta="Qué pasó" ayuda="Obligatorio si se perdió algo." maxlength="500" />
                    <div><x-boton wire:loading.attr="disabled">Confirmar el día</x-boton></div>
                </form>
            @endif

            <section class="flex flex-col gap-2 rounded-xl border border-stone-200 bg-white p-5">
                <h2 class="text-lg font-semibold">{{ $avance['seguidos'] }} de {{ App\Services\Piloto\AvancePiloto::META }} días seguidos sin pérdidas</h2>
                @if ($avance['seguidos'] >= App\Services\Piloto\AvancePiloto::META)
                    <p class="rounded-lg border border-green-300 bg-green-50 px-4 py-3 text-green-900" role="status">El piloto cumplió la meta.</p>
                @endif
                <ul class="divide-y divide-stone-200 text-sm">
                    @forelse ($avance['dias'] as $fila)
                        <li wire:key="dia-{{ $fila['fecha']->toDateString() }}" class="flex items-center justify-between gap-2">
                            <button type="button" wire:click="$set('fecha', '{{ $fila['fecha']->toDateString() }}')" class="min-h-11 text-amber-800 underline">{{ $fila['fecha']->translatedFormat('D j/m') }}</button>
                            <span @class(['text-green-800' => $fila['vale'], 'text-red-700' => $fila['vale'] === false, 'text-stone-600' => $fila['vale'] === null])>
                                {{ match (true) {
                                    $fila['graves'] > 0 => "No coincide: {$fila['graves']}",
                                    $fila['vale'] === false => 'Hubo pérdidas',
                                    $fila['vale'] === null => 'Falta confirmar',
                                    default => 'Sin pérdidas',
                                } }}
                            </span>
                        </li>
                    @empty
                        <li class="py-2 text-stone-600">Todavía no hay días con servicio.</li>
                    @endforelse
                </ul>
            </section>
        </div>
    </div>
</main>
