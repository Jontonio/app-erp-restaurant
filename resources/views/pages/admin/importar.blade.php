<?php

use App\Livewire\Concerns\EligeLocal;
use App\Services\Carta\FormatoCarta;
use App\Services\Carta\ImportarCarta;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Cargar la carta de un local desde Excel: se revisa, se muestra qué cambia y recién
 * entonces se guarda.
 */
new #[Title('Importar carta')] class extends Component
{
    use EligeLocal, WithFileUploads;

    private const VISIBLES = 30;

    /** @var TemporaryUploadedFile|null */
    public $archivo = null;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $resumen = null;

    public function mount(): void
    {
        Gate::authorize('editar-carta-comun');
    }

    public function updatedLocalId(): void
    {
        $this->reset('archivo', 'resumen');
        $this->resetErrorBag();
    }

    public function descargar(): BinaryFileResponse
    {
        Gate::authorize('editar-carta-comun');

        return Excel::download(new FormatoCarta($this->localElegido()), 'carta.xlsx');
    }

    public function updatedArchivo(ImportarCarta $importar): void
    {
        Gate::authorize('editar-carta-comun');
        $this->resumen = null;
        $this->validarArchivo();
        $this->resumen = $this->resumir($importar->analizar($this->archivo->getRealPath(), $this->localElegido()));
    }

    public function importar(ImportarCarta $importar): void
    {
        Gate::authorize('editar-carta-comun');
        $this->validarArchivo();
        // Mil filas pueden tardar más que el límite normal en un servidor lento.
        set_time_limit(120);

        $lectura = $importar->aplicar($this->archivo->getRealPath(), $this->localElegido());

        if ($lectura['errores'] !== []) {
            // La carta cambió después de la revisión.
            $this->resumen = $this->resumir($lectura);

            return;
        }

        $total = $lectura['nuevos'] + $lectura['existentes'];
        $this->reset('archivo', 'resumen');
        session()->flash('aviso', $total === 1 ? 'Se importó 1 producto.' : "Se importaron {$total} productos.");
        $this->redirectRoute('admin.carta', ['local' => $this->localId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return ['opcionesLocales' => $this->locales(), 'local' => $this->localElegido()];
    }

    private function validarArchivo(): void
    {
        $this->validate(['archivo' => ['required', 'file', 'mimes:xlsx', 'max:2048']]);
    }

    /**
     * @param  array<string, mixed>  $lectura
     * @return array<string, mixed>
     */
    private function resumir(array $lectura): array
    {
        return [
            ...array_diff_key($lectura, ['productos' => true]),
            'errores' => array_slice($lectura['errores'], 0, self::VISIBLES),
            'totalErrores' => count($lectura['errores']),
            'precios' => array_slice($lectura['precios'], 0, self::VISIBLES),
            'totalPrecios' => count($lectura['precios']),
        ];
    }
};
?>

<main class="mx-auto flex max-w-3xl flex-col gap-6 p-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-2xl font-semibold">Importar carta · {{ $local->nombre }}</h1>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <section class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
        <h2 class="text-lg font-semibold">1. Descarga y llena el formato</h2>
        <p class="text-stone-600">Trae los productos que ya tienes, con los precios de este local. Usa una fila por presentación (1/4, 1/2, entero). Una celda vacía no cambia nada, y lo que no esté en el archivo queda igual.</p>
        <div><x-boton type="button" tipo="secundario" wire:click="descargar" wire:loading.attr="disabled">Descargar formato</x-boton></div>
    </section>

    <section class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
        <h2 class="text-lg font-semibold">2. Sube el archivo</h2>
        <x-campo nombre="archivo" etiqueta="Archivo de Excel (.xlsx, hasta 2 MB)">
            <input id="archivo" type="file" wire:model="archivo" accept=".xlsx" class="min-h-11 rounded-lg border border-stone-300 bg-white p-2">
        </x-campo>
        <p wire:loading wire:target="archivo" role="status" class="text-stone-600">Revisando el archivo…</p>
    </section>

    @if ($resumen && $resumen['totalErrores'] > 0)
        <section role="alert" class="flex flex-col gap-2 rounded-xl border border-red-300 bg-red-50 p-5">
            <h2 class="text-lg font-semibold">No se guardó nada: corrige {{ $resumen['totalErrores'] === 1 ? '1 problema' : $resumen['totalErrores'].' problemas' }} y vuelve a subir el archivo</h2>
            <ul class="list-disc pl-5">
                @foreach ($resumen['errores'] as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
            @if ($resumen['totalErrores'] > count($resumen['errores']))
                <p>Y {{ $resumen['totalErrores'] - count($resumen['errores']) }} más.</p>
            @endif
        </section>
    @elseif ($resumen)
        <section class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
            <h2 class="text-lg font-semibold">3. Revisa y confirma</h2>
            <ul class="list-disc pl-5">
                <li>Productos nuevos: {{ $resumen['nuevos'] }}</li>
                <li>Productos que ya existían: {{ $resumen['existentes'] }}</li>
                @if ($resumen['categorias'])
                    <li>Categorías nuevas: {{ implode(', ', $resumen['categorias']) }}</li>
                @endif
                @if ($resumen['estaciones'])
                    <li>Estaciones nuevas: {{ implode(', ', $resumen['estaciones']) }}</li>
                @endif
                @if ($resumen['sinPrecio'])
                    <li class="text-amber-900">Sin ningún precio: {{ $resumen['sinPrecio'] }}. No se venderán hasta que lo pongas.</li>
                @endif
            </ul>

            @if ($resumen['totalPrecios'])
                <h3 class="font-medium">Precios que cambian: {{ $resumen['totalPrecios'] }}</h3>
                <ul class="text-sm text-stone-700">
                    @foreach ($resumen['precios'] as $cambio)
                        <li>{{ $cambio }}</li>
                    @endforeach
                    @if ($resumen['totalPrecios'] > count($resumen['precios']))
                        <li>Y {{ $resumen['totalPrecios'] - count($resumen['precios']) }} más.</li>
                    @endif
                </ul>
            @endif

            <div><x-boton type="button" wire:click="importar" wire:loading.attr="disabled">Importar</x-boton></div>
        </section>
    @endif
</main>
