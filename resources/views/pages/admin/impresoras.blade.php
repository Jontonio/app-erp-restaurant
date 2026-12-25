<?php

use App\Enums\ConexionImpresora;
use App\Enums\Permiso;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Estacion;
use App\Models\Impresora;
use App\Services\Impresion\ColaImpresion;
use App\Services\Impresion\VinculoImpresion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Impresoras')] class extends Component
{
    use EligeLocal;

    #[Locked]
    public ?int $impresoraId = null;

    public string $nombre = '';

    public string $conexion = 'windows';

    public string $destino = '';

    public int|string $columnas = 48;

    public bool $precuentas = false;

    public bool $notasVenta = false;

    /** @var array<int, int|string> */
    public array $estaciones = [];

    /** Se muestra una sola vez: en la base queda su hash. */
    #[Locked]
    public string $comando = '';

    public function updatedLocalId(): void
    {
        $this->cancelar();
        $this->reset('comando');
    }

    public function editar(int $id): void
    {
        $impresora = $this->impresora($id);

        $this->resetErrorBag();
        $this->impresoraId = $impresora->id;
        $this->nombre = $impresora->nombre;
        $this->conexion = $impresora->conexion->value;
        $this->destino = $impresora->destino;
        $this->columnas = $impresora->columnas;
        $this->precuentas = $impresora->precuentas;
        $this->notasVenta = $impresora->notas_venta;
        $this->estaciones = $impresora->estaciones()->pluck('id')->all();
    }

    public function cancelar(): void
    {
        $this->resetErrorBag();
        $this->reset('impresoraId', 'nombre', 'conexion', 'destino', 'columnas', 'precuentas', 'notasVenta', 'estaciones');
    }

    public function guardar(): void
    {
        Gate::authorize(Permiso::GestionarDispositivos->value);

        $local = $this->localElegido();
        $impresora = $this->impresoraId === null ? new Impresora(['local_id' => $local->id]) : $this->impresora($this->impresoraId);

        $datos = $this->validate([
            'nombre' => ['required', 'string', 'max:40', Rule::unique('impresoras', 'nombre')->where('local_id', $local->id)->ignore($impresora->id)],
            'conexion' => ['required', Rule::enum(ConexionImpresora::class)],
            'destino' => ['required', 'string', 'max:120', ...($this->conexion === ConexionImpresora::Red->value ? ['regex:/^[A-Za-z0-9.\-]+(:\d{1,5})?$/'] : [])],
            'columnas' => ['required', Rule::in([32, 42, 48])],
            'precuentas' => ['boolean'],
            'notasVenta' => ['boolean'],
            'estaciones' => ['array'],
            'estaciones.*' => ['integer', Rule::exists('estaciones', 'id')->where('local_id', $local->id)],
        ], ['destino.regex' => 'Escribe la dirección de la ticketera, por ejemplo 192.168.1.50:9100.']);

        DB::transaction(function () use ($local, $impresora, $datos): void {
            // Una sola ticketera por uso: con dos, cada nota saldría repetida.
            foreach (['precuentas' => $datos['precuentas'], 'notas_venta' => $datos['notasVenta']] as $uso => $activo) {
                if ($activo) {
                    Impresora::where('local_id', $local->id)->update([$uso => false]);
                }
            }

            $impresora->exists && $impresora->refresh();
            $impresora->fill([
                'nombre' => $datos['nombre'],
                'conexion' => $datos['conexion'],
                'destino' => $datos['destino'],
                'columnas' => $datos['columnas'],
                'precuentas' => $datos['precuentas'],
                'notas_venta' => $datos['notasVenta'],
            ])->save();

            Estacion::where('local_id', $local->id)->where('impresora_id', $impresora->id)->update(['impresora_id' => null]);
            Estacion::where('local_id', $local->id)->whereKey($datos['estaciones'])->update(['impresora_id' => $impresora->id]);
        });

        $this->cancelar();
        session()->flash('aviso', 'Ticketera guardada. Imprime una prueba para comprobarla.');
    }

    public function alternar(int $id): void
    {
        $impresora = $this->impresora($id);
        $impresora->update(['activo' => ! $impresora->activo]);
    }

    public function probar(int $id, ColaImpresion $cola): void
    {
        $cola->prueba($this->impresora($id), auth()->user());
        session()->flash('aviso', 'La prueba está en la cola: debe salir en unos segundos.');
    }

    public function vincular(VinculoImpresion $vinculo): void
    {
        Gate::authorize(Permiso::GestionarDispositivos->value);

        $token = $vinculo->generar($this->localElegido());
        $servidor = url('/');
        $this->comando = "powershell -ExecutionPolicy Bypass -File \"\$HOME\\Downloads\\impresion-erp.ps1\" -Instalar -Servidor \"{$servidor}\" -Token \"{$token}\"";
    }

    /**
     * @return array<string, mixed>
     */
    public function with(VinculoImpresion $vinculo): array
    {
        $local = $this->localElegido();

        return [
            'opcionesLocales' => $this->locales(),
            'impresoras' => Impresora::where('local_id', $local->id)->with('estaciones')->orderBy('nombre')->orderBy('id')->get(),
            'opcionesEstaciones' => Estacion::where('local_id', $local->id)->where('activo', true)->orderBy('nombre')->get(),
            'vinculado' => $local->impresion_token_hash !== null,
            'programaActivo' => $vinculo->estaActivo($local),
        ];
    }

    private function impresora(int $id): Impresora
    {
        Gate::authorize(Permiso::GestionarDispositivos->value);

        return Impresora::where('local_id', $this->localElegido()->id)->findOrFail($id);
    }
};
?>

<main class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Impresoras</h1>
            <p class="text-stone-600">Ticketeras térmicas del local. Los tickets salen solos desde la PC que tenga el programa.</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <x-aviso />

    <section class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
        <h2 class="text-lg font-semibold">1. Programa en la PC del local</h2>
        <p wire:poll.10s @class(['text-green-800' => $programaActivo, 'text-red-700' => ! $programaActivo])>
            {{ $programaActivo ? 'Conectado.' : ($vinculado ? 'Sin conexión: abre el programa en la PC.' : 'Todavía no se instaló.') }}
        </p>
        <ol class="flex list-decimal flex-col gap-2 pl-5">
            <li>En esa PC con Windows, <a href="{{ route('admin.impresoras.programa') }}" class="text-amber-800 underline">descarga el programa</a> en la carpeta Descargas.</li>
            <li>Genera el comando, cópialo, abre PowerShell desde el menú Inicio, pégalo y presiona Enter.</li>
        </ol>
        @if ($comando)
            <div class="flex flex-col gap-2" x-data="{ copiado: false }">
                <textarea x-ref="comando" readonly rows="4" aria-label="Comando para instalar" class="w-full rounded-lg border border-stone-300 bg-stone-50 p-3 font-mono text-sm">{{ $comando }}</textarea>
                <p class="text-sm text-stone-600">Se muestra una sola vez y contiene la clave del local: no la compartas.</p>
                <x-boton type="button" class="self-start" x-on:click="$refs.comando.select(); document.execCommand('copy'); copiado = true"><span x-text="copiado ? 'Copiado' : 'Copiar comando'">Copiar comando</span></x-boton>
            </div>
        @elseif ($vinculado)
            <x-boton type="button" tipo="secundario" class="self-start" wire:click="vincular" wire:confirm="La PC que imprime ahora dejará de hacerlo hasta que instales el comando nuevo. ¿Continuar?">Generar otro comando</x-boton>
        @else
            <x-boton type="button" class="self-start" wire:click="vincular">Generar comando</x-boton>
        @endif
    </section>

    <form wire:submit="guardar" class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5">
        <h2 class="text-lg font-semibold">{{ $impresoraId ? 'Editar ticketera' : '2. Agregar ticketera' }}</h2>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-campo nombre="nombre" etiqueta="Nombre" placeholder="Caja" />
            <x-campo nombre="conexion" etiqueta="Conexión">
                <select id="conexion" wire:model.live="conexion" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                    @foreach (App\Enums\ConexionImpresora::cases() as $opcion)
                        <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                    @endforeach
                </select>
            </x-campo>
            @if ($conexion === 'red')
                <x-campo wire:key="destino-red" nombre="destino" etiqueta="Dirección" placeholder="192.168.1.50:9100" ayuda="Sale en el ticket de configuración de la ticketera. El puerto suele ser 9100." />
            @else
                <x-campo wire:key="destino-windows" nombre="destino" etiqueta="Nombre en Windows" placeholder="EPSON TM-T20III Receipt" ayuda="Igual que en Configuración › Impresoras de esa PC." />
            @endif
            <x-campo nombre="columnas" etiqueta="Ancho del papel">
                <select id="columnas" wire:model="columnas" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                    <option value="48">80 mm (48 letras)</option>
                    <option value="42">80 mm (42 letras)</option>
                    <option value="32">58 mm (32 letras)</option>
                </select>
            </x-campo>
        </div>

        <fieldset class="flex flex-col gap-1">
            <legend class="mb-1 text-sm font-medium">Qué imprime</legend>
            <label class="flex min-h-11 items-center gap-3"><input type="checkbox" wire:model="notasVenta" class="size-5"> Boletas, facturas y notas de venta, al cobrar</label>
            <label class="flex min-h-11 items-center gap-3"><input type="checkbox" wire:model="precuentas" class="size-5"> Precuentas, al pedir la cuenta</label>
            @foreach ($opcionesEstaciones as $estacion)
                <label wire:key="opcion-{{ $estacion->id }}" class="flex min-h-11 items-center gap-3"><input type="checkbox" wire:model="estaciones" value="{{ $estacion->id }}" class="size-5"> Comandas de {{ $estacion->nombre }}</label>
            @endforeach
        </fieldset>

        <div class="flex gap-3">
            <x-boton wire:loading.attr="disabled">Guardar</x-boton>
            @if ($impresoraId)
                <x-boton type="button" tipo="secundario" wire:click="cancelar">Cancelar</x-boton>
            @endif
        </div>
    </form>

    <ul class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
        @forelse ($impresoras as $impresora)
            <li wire:key="impresora-{{ $impresora->id }}" class="flex flex-wrap items-center gap-3 px-4 py-3">
                <div class="grow">
                    <p class="font-medium">{{ $impresora->nombre }}{{ $impresora->activo ? '' : ' · desactivada' }}</p>
                    <p class="text-sm text-stone-600">
                        {{ $impresora->destino }} ·
                        {{ collect([$impresora->notas_venta ? 'boletas, facturas y notas de venta' : null, $impresora->precuentas ? 'precuentas' : null, ...$impresora->estaciones->map(fn ($estacion) => "comandas de {$estacion->nombre}")])->filter()->join(', ') ?: 'no imprime nada todavía' }}
                    </p>
                </div>
                @if ($impresora->activo)
                    <x-boton type="button" tipo="secundario" wire:click="probar({{ $impresora->id }})" wire:loading.attr="disabled">Imprimir prueba</x-boton>
                @endif
                <x-boton type="button" tipo="secundario" wire:click="editar({{ $impresora->id }})">Editar</x-boton>
                <x-boton type="button" tipo="secundario" wire:click="alternar({{ $impresora->id }})">{{ $impresora->activo ? 'Desactivar' : 'Activar' }}</x-boton>
            </li>
        @empty
            <li class="px-4 py-3 text-stone-600">Este local todavía no tiene ticketeras.</li>
        @endforelse
    </ul>
</main>
