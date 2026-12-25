@props(['turno'])

{{-- Conteo de billetes para cerrar un turno, propio o de otro cajero. --}}
@php($ajeno = $turno->user_id !== auth()->id())

<form wire:submit="cerrarTurno" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5"
    x-data="{
        arqueo: $wire.entangle('arqueo'),
        get contado() {
            return (Object.entries(this.arqueo).reduce((suma, [valor, cantidad]) => suma + parseInt(valor.slice(1)) * (parseInt(cantidad) || 0), 0) / 100).toFixed(2);
        },
    }">
    <h2 class="text-lg font-semibold">{{ $ajeno ? "Cerrar el turno de {$turno->user->name}" : 'Cerrar turno' }}</h2>
    <p class="text-sm text-stone-600">Cuenta los billetes y monedas de {{ $turno->caja->nombre }}.</p>
    <div class="grid grid-cols-2 gap-2">
        @foreach (App\Services\Caja\TurnosCaja::DENOMINACIONES as $denominacion)
            <label wire:key="den-{{ $denominacion }}" class="flex items-center justify-between gap-2 text-sm font-medium">
                S/ {{ rtrim(rtrim($denominacion, '0'), '.') }}
                <input type="number" x-model="arqueo['c{{ bcmul($denominacion, '100', 0) }}']" min="0" inputmode="numeric" placeholder="0" class="min-h-11 w-20 rounded-lg border border-stone-300 px-3 font-normal">
            </label>
        @endforeach
    </div>
    <p class="text-lg font-semibold">Contado: S/ <span x-text="contado"></span></p>
    @error('arqueo')
        <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
    @enderror
    <x-campo nombre="observacion" :etiqueta="$ajeno ? 'Por qué lo cierras tú' : 'Observación (opcional)'" />
    <div class="flex gap-2">
        <x-boton wire:loading.attr="disabled">Cerrar turno</x-boton>
        <x-boton tipo="secundario" type="button" wire:click="cancelarCierre">Volver</x-boton>
    </div>
</form>
