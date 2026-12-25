<?php

use App\Enums\Permiso;
use App\Enums\RegimenIgv;
use App\Enums\TipoDocumento;
use App\Exceptions\FacturacionRechazada;
use App\Models\Caja;
use App\Models\DatosFiscales;
use App\Models\Local;
use App\Models\RegimenEmpresa;
use App\Models\Serie;
use App\Models\TasaImpuesto;
use App\Services\Facturacion\ConfigurarFacturacion;
use App\Services\Facturacion\LeerCertificado;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Datos de la empresa para emitir comprobantes. Los secretos se escriben, pero nunca se muestran.
 */
new #[Title('Facturación')] class extends Component
{
    use WithFileUploads;

    public string $direccion = '';

    public string $ubigeo = '';

    public string $departamento = '';

    public string $provincia = '';

    public string $distrito = '';

    public string $regimen = '';

    public string $desde = '';

    public string $solUsuario = '';

    public string $solClave = '';

    /** @var TemporaryUploadedFile|null */
    public $archivo = null;

    public string $claveCertificado = '';

    /** @var array<int, string> */
    public array $codigos = [];

    #[Locked]
    public ?int $serieId = null;

    public string $serieNombre = '';

    public int|string $serieUltimo = 0;

    /**
     * Cubre también las acciones, que no pasan por el middleware de la ruta.
     */
    public function boot(): void
    {
        Gate::authorize(Permiso::ConfigurarFacturacion->value);

        // En desarrollo, debugbar guarda cada petición en el disco, con las claves escritas aquí.
        if (app()->bound('debugbar')) {
            app('debugbar')->disable();
        }
    }

    public function mount(): void
    {
        $datos = DatosFiscales::actuales();

        foreach (['direccion', 'ubigeo', 'departamento', 'provincia', 'distrito'] as $campo) {
            $this->{$campo} = (string) $datos->{$campo};
        }

        $this->desde = today()->toDateString();
        $this->codigos = Local::pluck('codigo_sunat', 'id')->all();
    }

    public function guardarDomicilio(ConfigurarFacturacion $configurar): void
    {
        $configurar->domicilio($this->validate([
            'direccion' => ['required', 'string', 'max:200'],
            'ubigeo' => ['required', 'digits:6'],
            'departamento' => ['required', 'string', 'max:60'],
            'provincia' => ['required', 'string', 'max:60'],
            'distrito' => ['required', 'string', 'max:60'],
        ]));

        session()->flash('aviso', 'Domicilio fiscal guardado.');
    }

    public function guardarRegimen(ConfigurarFacturacion $configurar): void
    {
        $datos = $this->validate([
            'regimen' => ['required', Rule::enum(RegimenIgv::class)],
            'desde' => ['required', 'date_format:Y-m-d'],
        ]);

        $this->intentar('desde', function () use ($configurar, $datos): void {
            $configurar->regimen(RegimenIgv::from($datos['regimen']), CarbonImmutable::parse($datos['desde']));
            $this->reset('regimen');
            session()->flash('aviso', 'Régimen de IGV guardado.');
        });
    }

    public function quitarRegimen(int $id, ConfigurarFacturacion $configurar): void
    {
        $this->intentar('desde', fn () => $configurar->quitarRegimen(RegimenEmpresa::findOrFail($id)));
    }

    public function guardarClaveSol(ConfigurarFacturacion $configurar): void
    {
        $datos = $this->validate([
            'solUsuario' => ['required', 'string', 'max:20', 'alpha_num:ascii'],
            'solClave' => ['required', 'string', 'max:60'],
        ]);

        $configurar->claveSol($datos['solUsuario'], $datos['solClave']);
        $this->reset('solUsuario', 'solClave');
        session()->flash('aviso', 'Clave SOL guardada.');
    }

    public function guardarCertificado(LeerCertificado $leer, ConfigurarFacturacion $configurar): void
    {
        $this->validate([
            'archivo' => ['required', 'file', 'extensions:pfx,p12,pem', 'max:100'],
            'claveCertificado' => ['nullable', 'string', 'max:200'],
        ]);

        $contenido = $this->archivo->get();
        $clave = $this->claveCertificado;
        // La copia temporal trae la clave privada: no debe quedar en el disco.
        $this->archivo->delete();
        $this->reset('archivo', 'claveCertificado');

        $this->intentar('archivo', function () use ($leer, $configurar, $contenido, $clave): void {
            $configurar->certificado($leer->handle($contenido, $clave, auth()->user()->empresa->ruc));
            session()->flash('aviso', 'Certificado guardado.');
        });
    }

    public function guardarCodigo(int $localId): void
    {
        $local = Local::findOrFail($localId);
        $this->validate(["codigos.{$local->id}" => ['required', 'digits:4']], [], ["codigos.{$local->id}" => 'código']);
        $local->update(['codigo_sunat' => $this->codigos[$local->id]]);
        session()->flash('aviso', "Código de {$local->nombre} guardado.");
    }

    public function crearSeries(int $cajaId, ConfigurarFacturacion $configurar): void
    {
        $configurar->crearSeries(Caja::findOrFail($cajaId));
        session()->flash('aviso', 'Series creadas.');
    }

    public function editarSerie(int $id): void
    {
        $serie = Serie::findOrFail($id);

        $this->resetErrorBag();
        $this->serieId = $serie->id;
        $this->serieNombre = $serie->serie;
        $this->serieUltimo = $serie->ultimo_numero;
    }

    public function cancelarSerie(): void
    {
        $this->resetErrorBag();
        $this->reset('serieId', 'serieNombre', 'serieUltimo');
    }

    public function guardarSerie(ConfigurarFacturacion $configurar): void
    {
        $serie = Serie::findOrFail($this->serieId);
        $this->serieNombre = mb_strtoupper(trim($this->serieNombre));
        $datos = $this->validate([
            'serieNombre' => ['required', 'string', 'size:4'],
            'serieUltimo' => ['required', 'integer', 'min:0', 'max:99999998'],
        ]);

        $this->intentar('serieNombre', function () use ($configurar, $serie, $datos): void {
            $configurar->continuarSerie($serie, $datos['serieNombre'], (int) $datos['serieUltimo']);
            $this->cancelarSerie();
            session()->flash('aviso', 'Serie guardada.');
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function with(ConfigurarFacturacion $configurar): array
    {
        return [
            'empresa' => auth()->user()->empresa,
            'datos' => DatosFiscales::actuales(),
            'pendientes' => $configurar->pendientes(),
            'regimenes' => RegimenEmpresa::orderByDesc('desde')->get(),
            'tasas' => TasaImpuesto::where(fn ($query) => $query->whereNull('hasta')->orWhere('hasta', '>=', today()))->orderBy('desde')->get()->groupBy('regimen'),
            'locales' => Local::orderBy('nombre')->orderBy('id')->get(),
            'cajas' => Caja::with(['series' => fn ($series) => $series->whereIn('tipo_documento', TipoDocumento::electronicos())->orderBy('id')])->orderBy('nombre')->orderBy('id')->get()->groupBy('local_id'),
            'tiposElectronicos' => count(TipoDocumento::electronicos()),
        ];
    }

    private function intentar(string $campo, Closure $accion): void
    {
        try {
            $accion();
        } catch (FacturacionRechazada $rechazo) {
            $this->addError($campo, $rechazo->getMessage());
        }
    }
};
?>

<main class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-8">
    <div>
        <h1 class="text-2xl font-semibold">Facturación</h1>
        <p class="text-stone-600">{{ $empresa->razon_social }} · RUC {{ $empresa->ruc }}</p>
    </div>

    <x-aviso />

    @if ($pendientes)
        <div class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-amber-900" role="status">
            <p class="font-medium">Falta para poder emitir:</p>
            <ul class="list-disc pl-5">
                @foreach ($pendientes as $pendiente)
                    <li>{{ $pendiente }}</li>
                @endforeach
            </ul>
        </div>
    @else
        <p class="rounded-lg border border-green-300 bg-green-50 px-4 py-3 text-green-900" role="status">Los datos para emitir están completos.</p>
    @endif

    <form wire:submit="guardarDomicilio" class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5">
        <h2 class="text-lg font-semibold">1. Domicilio fiscal</h2>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-campo nombre="direccion" etiqueta="Dirección" ayuda="Igual que en la ficha RUC." />
            <x-campo nombre="ubigeo" etiqueta="Ubigeo" inputmode="numeric" maxlength="6" ayuda="6 cifras, por ejemplo 150101 para el Cercado de Lima." />
            <x-campo nombre="departamento" etiqueta="Departamento" />
            <x-campo nombre="provincia" etiqueta="Provincia" />
            <x-campo nombre="distrito" etiqueta="Distrito" />
        </div>
        <x-boton class="self-start" wire:loading.attr="disabled">Guardar domicilio</x-boton>
    </form>

    <form wire:submit="guardarRegimen" class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5">
        <div>
            <h2 class="text-lg font-semibold">2. Régimen de IGV</h2>
            <p class="text-stone-600">Lo define tu contador. La tasa especial tiene requisitos de ventas y de actividad.</p>
        </div>
        @if ($regimenes->isNotEmpty())
            <ul class="divide-y divide-stone-200">
                @foreach ($regimenes as $guardado)
                    <li wire:key="regimen-{{ $guardado->id }}" class="flex flex-wrap items-center gap-3 py-2">
                        <span class="grow">{{ $guardado->regimen->etiqueta() }}, desde el {{ $guardado->desde->format('d/m/Y') }}</span>
                        @if ($guardado->desde->isFuture())
                            <x-boton type="button" tipo="secundario" wire:click="quitarRegimen({{ $guardado->id }})">Quitar</x-boton>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        <div class="grid gap-4 sm:grid-cols-2">
            <x-campo nombre="regimen" etiqueta="Régimen">
                <select id="regimen" wire:model="regimen" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                    <option value="">Elige</option>
                    @foreach (App\Enums\RegimenIgv::cases() as $opcion)
                        <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                    @endforeach
                </select>
            </x-campo>
            <x-campo nombre="desde" etiqueta="Desde" type="date" />
        </div>
        <ul class="text-sm text-stone-600">
            @foreach (App\Enums\RegimenIgv::cases() as $opcion)
                <li>{{ $opcion->etiqueta() }}: {{ $tasas->get($opcion->value)?->map(fn ($tasa) => (float) $tasa->total().' % '.($tasa->hasta ? 'hasta el '.$tasa->hasta->format('d/m/Y') : 'desde el '.$tasa->desde->format('d/m/Y')))->join(', ') ?? 'sin tasa cargada' }}</li>
            @endforeach
        </ul>
        <x-boton class="self-start" wire:loading.attr="disabled">Guardar régimen</x-boton>
    </form>

    <form wire:submit="guardarClaveSol" class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5" autocomplete="off">
        <div>
            <h2 class="text-lg font-semibold">3. Usuario y clave SOL</h2>
            <p class="text-stone-600">{{ $datos->sol_clave ? 'Ya hay una clave guardada y cifrada. Escribe otra solo para reemplazarla.' : 'Crea en SUNAT un usuario secundario solo para emitir. No uses tu clave principal.' }}</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-campo nombre="solUsuario" etiqueta="Usuario secundario" autocomplete="off" />
            <x-campo nombre="solClave" etiqueta="Clave" type="password" autocomplete="new-password" />
        </div>
        <x-boton class="self-start" wire:loading.attr="disabled">Guardar clave SOL</x-boton>
    </form>

    <form wire:submit="guardarCertificado" class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5" autocomplete="off">
        <div>
            <h2 class="text-lg font-semibold">4. Certificado digital</h2>
            @if ($datos->certificado_vence_at)
                <p @class(['text-stone-600' => $datos->certificado_vence_at->gt(now()->addDays(30)), 'text-red-700' => $datos->certificado_vence_at->lte(now()->addDays(30))])>{{ $datos->certificado_titular }} · vence el {{ $datos->certificado_vence_at->format('d/m/Y') }}</p>
                @unless ($datos->certificado_con_ruc)
                    <p class="text-red-700">El certificado no menciona el RUC {{ $empresa->ruc }}. Comprueba que sea el de esta empresa.</p>
                @endunless
            @else
                <p class="text-stone-600">Se guarda cifrado y no se puede volver a descargar.</p>
            @endif
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-campo nombre="archivo" etiqueta="Archivo .pfx, .p12 o .pem">
                <input id="archivo" type="file" wire:model="archivo" accept=".pfx,.p12,.pem" class="min-h-11 rounded-lg border border-stone-300 bg-white p-2">
            </x-campo>
            <x-campo nombre="claveCertificado" etiqueta="Contraseña del archivo" type="password" autocomplete="new-password" />
        </div>
        <x-boton class="self-start" wire:loading.attr="disabled">Guardar certificado</x-boton>
    </form>

    <section class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5">
        <div>
            <h2 class="text-lg font-semibold">5. Locales y series</h2>
            <p class="text-stone-600">Si ya emitías con otro sistema, usa una serie nueva o indica el último número que usaste. Después del primer comprobante, la serie ya no cambia.</p>
        </div>
        @foreach ($locales as $local)
            <div wire:key="local-{{ $local->id }}" class="flex flex-col gap-3 border-t border-stone-200 pt-4">
                <form wire:submit="guardarCodigo({{ $local->id }})" class="flex flex-wrap items-end gap-3">
                    <h3 class="grow self-center font-medium">{{ $local->nombre }}</h3>
                    <x-campo nombre="codigos.{{ $local->id }}" etiqueta="Código de establecimiento" inputmode="numeric" maxlength="4" ayuda="0000 si es el domicilio fiscal." />
                    <x-boton tipo="secundario">Guardar código</x-boton>
                </form>
                @forelse ($cajas->get($local->id, []) as $caja)
                    <div wire:key="caja-{{ $caja->id }}" class="flex flex-col gap-2">
                        <div class="flex flex-wrap items-center gap-3">
                            <p class="grow font-medium text-stone-700">{{ $caja->nombre }}{{ $caja->activo ? '' : ' · desactivada' }}</p>
                            @if ($caja->series->count() < $tiposElectronicos)
                                <x-boton type="button" wire:click="crearSeries({{ $caja->id }})" wire:loading.attr="disabled">Crear series</x-boton>
                            @endif
                        </div>
                        <ul class="divide-y divide-stone-100">
                            @foreach ($caja->series as $serie)
                                <li wire:key="serie-{{ $serie->id }}" class="flex flex-wrap items-center gap-3 py-2">
                                    @if ($serieId === $serie->id)
                                        <form wire:submit="guardarSerie" class="flex grow flex-wrap items-end gap-3">
                                            <x-campo nombre="serieNombre" etiqueta="{{ $serie->tipo_documento->etiqueta() }}" maxlength="4" />
                                            <x-campo nombre="serieUltimo" etiqueta="Último número usado" type="number" min="0" />
                                            <x-boton>Guardar serie</x-boton>
                                            <x-boton type="button" tipo="secundario" wire:click="cancelarSerie">Cancelar</x-boton>
                                        </form>
                                    @else
                                        <span class="grow">{{ $serie->tipo_documento->etiqueta() }}: <strong>{{ $serie->serie }}</strong>, sigue el {{ $serie->ultimo_numero + 1 }}</span>
                                        @unless ($serie->usada())
                                            <x-boton type="button" tipo="secundario" wire:click="editarSerie({{ $serie->id }})">Cambiar</x-boton>
                                        @endunless
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @empty
                    <p class="text-stone-600">Este local todavía no tiene cajas. Se crean en Caja.</p>
                @endforelse
            </div>
        @endforeach
    </section>
</main>
