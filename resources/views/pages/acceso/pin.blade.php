<?php

use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Entrar con PIN')] class extends Component
{
    public ?int $usuarioId = null;

    public string $pin = '';

    public function elegir(int $usuarioId): void
    {
        $this->resetErrorBag();
        $this->usuarioId = $usuarioId;
        $this->pin = '';
    }

    public function volver(): void
    {
        $this->resetErrorBag();
        $this->reset();
    }

    public function entrar(AccesoPorPin $acceso, VinculoDispositivo $vinculo): void
    {
        try {
            $this->validate([
                'usuarioId' => ['required', 'integer'],
                'pin' => ['required', 'digits:4'],
            ]);

            $acceso->entrar($vinculo->actual() ?? abort(403), $this->usuarioId, $this->pin);
        } catch (ValidationException $e) {
            $this->pin = '';

            throw $e;
        }

        $this->redirectRoute('inicio');
    }

    /**
     * @return array<string, mixed>
     */
    public function with(AccesoPorPin $acceso, VinculoDispositivo $vinculo): array
    {
        $dispositivo = $vinculo->actual() ?? abort(403);
        $personal = $acceso->personal($dispositivo);

        return [
            'dispositivo' => $dispositivo,
            'personal' => $personal,
            'elegido' => $personal->find($this->usuarioId),
        ];
    }
};
?>

<x-acceso :titulo="$elegido ? 'Hola, '.$elegido->name : '¿Quién eres?'" :bajada="$dispositivo->local->nombre.' · '.$dispositivo->nombre" :ancho="$elegido ? 'max-w-xs' : 'max-w-2xl'">
    @if ($elegido)
        <div
            wire:key="teclado-{{ $elegido->id }}"
            x-data="{
                enviando: false,
                async marcar(digito) {
                    if (this.enviando || $wire.pin.length >= 4) return;
                    $wire.pin += digito;
                    if ($wire.pin.length < 4) return;
                    this.enviando = true;
                    try { await $wire.entrar(); } finally { this.enviando = false; }
                },
            }"
            x-on:keydown.window="/^[0-9]$/.test($event.key) ? marcar($event.key) : ($event.key === 'Backspace' && ($wire.pin = $wire.pin.slice(0, -1)))"
            class="flex w-full flex-col gap-5"
        >
            <p class="text-sm font-medium">Escribe tu PIN de 4 dígitos</p>
            <div class="flex gap-4" role="status" x-bind:aria-label="$wire.pin.length + ' de 4 dígitos'" x-bind:class="enviando && 'animate-pulse'">
                @for ($i = 0; $i < 4; $i++)
                    <span class="size-5 rounded-full border-2 border-marca-700 transition-colors" x-bind:class="$wire.pin.length > {{ $i }} && 'bg-marca-700'"></span>
                @endfor
            </div>

            @error('pin')
                <p class="aviso aviso-peligro" role="alert"><x-icono nombre="alerta" class="mt-0.5" /> <span>{{ $message }}</span></p>
            @enderror

            <div class="grid grid-cols-3 gap-3">
                @foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9] as $digito)
                    <button type="button" x-on:click="marcar('{{ $digito }}')" class="tarjeta h-16 text-2xl font-medium hover:bg-marca-50 active:bg-marca-100">{{ $digito }}</button>
                @endforeach
                <button type="button" wire:click="volver" class="h-16 rounded-xl font-medium text-tinta-suave hover:bg-marca-50 active:bg-marca-100">Volver</button>
                <button type="button" x-on:click="marcar('0')" class="tarjeta h-16 text-2xl font-medium hover:bg-marca-50 active:bg-marca-100">0</button>
                <button type="button" x-on:click="$wire.pin = $wire.pin.slice(0, -1)" class="flex h-16 items-center justify-center gap-2 rounded-xl font-medium text-tinta-suave hover:bg-marca-50 active:bg-marca-100"><x-icono nombre="borrar" /> Borrar</button>
            </div>
        </div>
    @else
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            @forelse ($personal as $persona)
                <button type="button" wire:key="persona-{{ $persona->id }}" wire:click="elegir({{ $persona->id }})"
                    class="tarjeta flex min-h-28 flex-col items-start justify-between gap-3 p-4 text-left hover:border-marca-700 hover:bg-marca-50 active:bg-marca-100">
                    <x-icono :nombre="match ($persona->rol()) { App\Enums\Rol::Mozo => 'mesa', App\Enums\Rol::Cajero => 'caja', App\Enums\Rol::Cocina => 'cocina', App\Enums\Rol::Almacenero => 'stock', default => 'usuario' }" class="size-6 text-marca-700" />
                    <span>
                        <span class="block text-lg leading-tight font-medium">{{ $persona->name }}</span>
                        <span class="block text-sm text-tinta-suave">{{ $persona->rol()->etiqueta() }}</span>
                    </span>
                </button>
            @empty
                <x-vacio icono="usuarios" class="col-span-full">Este local aún no tiene personal con PIN.</x-vacio>
            @endforelse
        </div>

        <a href="{{ route('login') }}" class="enlace self-start py-2">Soy dueño o administrador</a>
    @endif
</x-acceso>
