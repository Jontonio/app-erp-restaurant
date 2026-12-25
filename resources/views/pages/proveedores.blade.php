<?php

use App\Enums\DocumentoIdentidad;
use App\Enums\Permiso;
use App\Models\Proveedor;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Proveedores')] class extends Component
{
    #[Locked]
    public ?int $proveedorId = null;

    public string $nombre = '';

    public string $ruc = '';

    public string $telefono = '';

    public function editar(int $id): void
    {
        $proveedor = $this->proveedor($id);

        $this->resetErrorBag();
        $this->proveedorId = $proveedor->id;
        $this->nombre = $proveedor->nombre;
        $this->ruc = $proveedor->ruc ?? '';
        $this->telefono = $proveedor->telefono ?? '';
    }

    public function cancelar(): void
    {
        $this->resetErrorBag();
        $this->reset();
    }

    public function guardar(EmpresaActual $empresa): void
    {
        Gate::authorize(Permiso::GestionarStock->value);
        $proveedor = $this->proveedorId === null ? new Proveedor : $this->proveedor($this->proveedorId);

        foreach (['nombre', 'ruc', 'telefono'] as $campo) {
            $this->{$campo} = trim($this->{$campo});
        }

        $unico = fn (string $campo) => Rule::unique('proveedores', $campo)->where('empresa_id', $empresa->idObligatorio())->ignore($proveedor->id);
        $datos = $this->validate([
            'nombre' => ['required', 'string', 'max:150', $unico('nombre')],
            'ruc' => ['nullable', 'string', $unico('ruc'), function (string $campo, string $valor, Closure $rechazar): void {
                if (! DocumentoIdentidad::Ruc->acepta($valor)) {
                    $rechazar('Ese RUC no es válido. Revisa los 11 dígitos.');
                }
            }],
            'telefono' => ['nullable', 'string', 'max:20'],
        ]);

        $proveedor->fill([
            'nombre' => $datos['nombre'],
            'ruc' => $datos['ruc'] ?: null,
            'telefono' => $datos['telefono'] ?: null,
        ])->save();

        $this->cancelar();
        session()->flash('aviso', 'Proveedor guardado.');
    }

    public function alternar(int $id): void
    {
        $proveedor = $this->proveedor($id);
        $proveedor->update(['activo' => ! $proveedor->activo]);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return ['proveedores' => Proveedor::orderByDesc('activo')->orderBy('nombre')->get()];
    }

    private function proveedor(int $id): Proveedor
    {
        Gate::authorize(Permiso::GestionarStock->value);

        return Proveedor::findOrFail($id);
    }
};
?>

<main class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-8">
    <div>
        <h1 class="text-2xl font-semibold">Proveedores</h1>
        <p class="text-stone-600">A quién le compras. Valen para todos los locales de la empresa.</p>
    </div>

    <x-aviso />

    <form wire:submit="guardar" class="flex flex-wrap items-start gap-4 rounded-xl border border-stone-200 bg-white p-5">
        <x-campo nombre="nombre" :etiqueta="$proveedorId ? 'Cambiar nombre' : 'Nuevo proveedor'" placeholder="Avícola San Juan" />
        <x-campo nombre="ruc" etiqueta="RUC (opcional)" inputmode="numeric" maxlength="11" />
        <x-campo nombre="telefono" etiqueta="Teléfono (opcional)" type="tel" maxlength="20" />
        <div class="flex gap-3 pt-6">
            <x-boton wire:loading.attr="disabled">Guardar</x-boton>
            @if ($proveedorId)
                <x-boton type="button" tipo="secundario" wire:click="cancelar">Cancelar</x-boton>
            @endif
        </div>
    </form>

    <ul class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
        @forelse ($proveedores as $proveedor)
            <li wire:key="proveedor-{{ $proveedor->id }}" class="flex flex-wrap items-center gap-3 px-4 py-3">
                <div class="min-w-0 grow">
                    <p class="break-words font-medium">{{ $proveedor->nombre }}</p>
                    <p class="text-sm text-stone-600">{{ $proveedor->ruc ? "RUC {$proveedor->ruc}" : 'Sin RUC' }}{{ $proveedor->telefono ? " · {$proveedor->telefono}" : '' }}{{ $proveedor->activo ? '' : ' · desactivado' }}</p>
                </div>
                <x-boton type="button" tipo="secundario" wire:click="editar({{ $proveedor->id }})">Editar</x-boton>
                <x-boton type="button" tipo="secundario" wire:click="alternar({{ $proveedor->id }})">{{ $proveedor->activo ? 'Desactivar' : 'Activar' }}</x-boton>
            </li>
        @empty
            <li class="px-4 py-3 text-stone-600">Todavía no hay proveedores.</li>
        @endforelse
    </ul>
</main>
