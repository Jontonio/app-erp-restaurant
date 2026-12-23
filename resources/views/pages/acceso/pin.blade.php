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

<main class="mx-auto flex min-h-screen max-w-2xl flex-col justify-center gap-6 p-6">
    <div class="text-center">
        <h1 class="text-2xl font-semibold">{{ $elegido ? "Hola, {$elegido->name}" : '¿Quién eres?' }}</h1>
        <p class="text-stone-600">{{ $dispositivo->local->nombre }} · {{ $dispositivo->nombre }}</p>
    </div>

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
            class="mx-auto flex w-full max-w-xs flex-col gap-5"
        >
            <div class="flex justify-center gap-4" role="status" x-bind:aria-label="$wire.pin.length + ' de 4 dígitos'">
                @for ($i = 0; $i < 4; $i++)
                    <span class="size-4 rounded-full border-2 border-amber-700" x-bind:class="$wire.pin.length > {{ $i }} && 'bg-amber-700'"></span>
                @endfor
            </div>

            @error('pin')
                <p class="text-center text-red-700" role="alert">{{ $message }}</p>
            @enderror

            <div class="grid grid-cols-3 gap-3">
                @foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9] as $digito)
                    <button type="button" x-on:click="marcar('{{ $digito }}')" class="h-16 rounded-xl border border-stone-300 bg-white text-2xl active:bg-stone-200">{{ $digito }}</button>
                @endforeach
                <button type="button" wire:click="volver" class="h-16 rounded-xl text-stone-700 active:bg-stone-200">Volver</button>
                <button type="button" x-on:click="marcar('0')" class="h-16 rounded-xl border border-stone-300 bg-white text-2xl active:bg-stone-200">0</button>
                <button type="button" x-on:click="$wire.pin = $wire.pin.slice(0, -1)" class="h-16 rounded-xl text-stone-700 active:bg-stone-200">Borrar</button>
            </div>
        </div>
    @else
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            @forelse ($personal as $persona)
                <button type="button" wire:key="persona-{{ $persona->id }}" wire:click="elegir({{ $persona->id }})"
                    class="flex min-h-24 flex-col items-center justify-center rounded-xl border border-stone-300 bg-white p-3 active:bg-stone-200">
                    <span class="text-lg font-medium">{{ $persona->name }}</span>
                    <span class="text-sm text-stone-600">{{ $persona->rol()->etiqueta() }}</span>
                </button>
            @empty
                <p class="col-span-full text-center text-stone-600">Este local aún no tiene personal con PIN.</p>
            @endforelse
        </div>

        <a href="{{ route('login') }}" class="py-2 text-center text-amber-800 underline">Soy dueño o administrador</a>
    @endif
</main>
