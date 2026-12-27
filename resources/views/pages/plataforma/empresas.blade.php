<?php

use App\Enums\Rubro;
use App\Models\Empresa;
use App\Services\Plataforma\AltaEmpresa;
use App\Services\Respaldos\AlmacenRespaldos;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Empresas')] class extends Component
{
    public string $ruc = '';

    public string $razonSocial = '';

    public string $rubro = 'polleria';

    public string $local = 'Local principal';

    public string $dueno = '';

    public string $email = '';

    public string $password = '';

    /**
     * El middleware de la ruta no distingue a un superadministrador desactivado.
     */
    public function boot(): void
    {
        abort_unless((bool) auth('plataforma')->user()?->activo, 403);
    }

    public function crear(AltaEmpresa $alta): void
    {
        $datos = $this->validate([
            'ruc' => ['required', 'digits:11', Rule::unique('empresas', 'ruc')],
            'razonSocial' => ['required', 'string', 'max:255'],
            'rubro' => ['required', Rule::enum(Rubro::class)],
            'local' => ['required', 'string', 'max:255'],
            'dueno' => ['required', 'string', 'max:60'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $empresa = $alta->handle([
            'ruc' => $datos['ruc'],
            'razon_social' => $datos['razonSocial'],
            'rubro' => Rubro::from($datos['rubro']),
            'local' => $datos['local'],
            'dueno' => $datos['dueno'],
            'email' => $datos['email'],
            'password' => $datos['password'],
        ]);

        $this->reset();
        session()->flash('aviso', "Se creó {$empresa->razon_social}.");
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return [
            'empresas' => Empresa::query()->orderBy('razon_social')->orderBy('id')->get(),
            'respaldos' => $this->respaldos(app(AlmacenRespaldos::class)),
        ];
    }

    /**
     * @return array{problema: ?string, ultima: ?CarbonImmutable}
     */
    private function respaldos(AlmacenRespaldos $almacen): array
    {
        try {
            return ['problema' => $almacen->problema(), 'ultima' => array_values($almacen->copias())[0] ?? null];
        } catch (Throwable $e) {
            report($e);

            return ['problema' => 'No se puede leer el almacén de copias de seguridad.', 'ultima' => null];
        }
    }
};
?>

<main class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-8">
    <h1 class="text-2xl font-semibold">Empresas</h1>
    <x-aviso />
    <x-estado-respaldos :problema="$respaldos['problema']" :ultima="$respaldos['ultima']" />

    <form wire:submit="crear" class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5">
        <h2 class="text-lg font-semibold">Nueva empresa</h2>

        <div class="grid gap-4 sm:grid-cols-2">
            <x-campo nombre="ruc" etiqueta="RUC" inputmode="numeric" maxlength="11" />
            <x-campo nombre="razonSocial" etiqueta="Razón social" />
            <x-campo nombre="rubro" etiqueta="Rubro">
                <select id="rubro" wire:model="rubro" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                    @foreach (App\Enums\Rubro::cases() as $opcion)
                        <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                    @endforeach
                </select>
            </x-campo>
            <x-campo nombre="local" etiqueta="Nombre del primer local" />
            <x-campo nombre="dueno" etiqueta="Nombre del dueño" autocomplete="off" />
            <x-campo nombre="email" etiqueta="Correo del dueño" type="email" autocomplete="off" />
            <x-campo nombre="password" etiqueta="Contraseña inicial" type="password" autocomplete="new-password"
                ayuda="Mínimo 8 caracteres. El dueño puede cambiarla en Mi cuenta." />
        </div>

        <div><x-boton wire:loading.attr="disabled">Crear empresa</x-boton></div>
    </form>

    <ul class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
        @forelse ($empresas as $empresa)
            <li wire:key="empresa-{{ $empresa->id }}" class="px-4 py-3">
                <p class="font-medium">{{ $empresa->razon_social }}</p>
                <p class="text-sm text-stone-600">RUC {{ $empresa->ruc }} · {{ $empresa->rubro->etiqueta() }} · {{ $empresa->estado->value }}</p>
            </li>
        @empty
            <li class="px-4 py-3 text-stone-600">Todavía no hay empresas.</li>
        @endforelse
    </ul>
</main>
