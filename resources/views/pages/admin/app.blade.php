<?php

use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Models\Auditoria;
use App\Models\ConfiguracionApp;
use App\Services\AppMovil\ComprobantesDeApp;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Marca y opciones de la app móvil. Los equipos vinculados toman los cambios solos.
 */
new #[Title('App móvil')] class extends Component
{
    use WithFileUploads;

    /** Con menos contraste, el texto blanco de los botones no se lee. */
    private const CONTRASTE_MINIMO = 4.5;

    public string $nombre = '';

    public string $lema = '';

    public string $colorMarca = '';

    public string $colorAcento = '';

    /** @var array<string, TemporaryUploadedFile|null> */
    public array $imagenes = ['logo' => null, 'portada' => null, 'qr_yape' => null, 'qr_plin' => null];

    /** @var array<string, bool> */
    public array $quitar = ['logo' => false, 'portada' => false, 'qr_yape' => false, 'qr_plin' => false];

    /** @var list<string> */
    public array $atenciones = [];

    /** @var list<string> */
    public array $medios = [];

    public bool $notaVenta = true;

    public bool $dictado = true;

    public bool $pedirNombre = true;

    public bool $sugerirBebidas = true;

    public string $mensajeTicket = '';

    /**
     * Cubre también las acciones, que no pasan por el middleware de la ruta.
     */
    public function boot(): void
    {
        Gate::authorize(Permiso::GestionarDispositivos->value);
    }

    public function mount(): void
    {
        $ajustes = ConfiguracionApp::actual();
        $this->nombre = (string) $ajustes->nombre;
        $this->lema = (string) $ajustes->lema;
        $this->colorMarca = $ajustes->color_marca;
        $this->colorAcento = $ajustes->color_acento;
        $this->atenciones = $ajustes->atenciones;
        $this->medios = $ajustes->medios_pago;
        $this->notaVenta = $ajustes->nota_venta;
        $this->dictado = $ajustes->dictado;
        $this->pedirNombre = $ajustes->pedir_nombre;
        $this->sugerirBebidas = $ajustes->sugerir_bebidas;
        $this->mensajeTicket = (string) $ajustes->mensaje_ticket;
    }

    public function guardar(EmpresaActual $empresa): void
    {
        $this->resetErrorBag();
        $datos = $this->validate([
            'nombre' => ['nullable', 'string', 'max:40'],
            'lema' => ['nullable', 'string', 'max:60'],
            'colorMarca' => ['required', 'hex_color', 'size:7', function (string $campo, string $color, Closure $fallo): void {
                if (preg_match('/^#[0-9a-f]{6}$/i', $color) === 1 && $this->contrasteConBlanco($color) < self::CONTRASTE_MINIMO) {
                    $fallo('Elige un tono más oscuro: con este no se leen los botones.');
                }
            }],
            'colorAcento' => ['required', 'hex_color', 'size:7'],
            'imagenes.*' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
            'atenciones' => ['required', 'array', 'min:1'],
            'atenciones.*' => [Rule::in(array_keys(ConfiguracionApp::ATENCIONES))],
            'medios' => ['required', 'array', 'min:1'],
            'medios.*' => [Rule::enum(MedioPago::class)],
            'mensajeTicket' => ['nullable', 'string', 'max:120'],
        ], [
            'atenciones.required' => 'Marca al menos una.',
            'medios.required' => 'Marca al menos un medio de pago.',
        ], ['colorMarca' => 'color principal', 'colorAcento' => 'color de detalle', 'imagenes.*' => 'imagen', 'mensajeTicket' => 'mensaje']);

        $ajustes = ConfiguracionApp::actual();
        $antes = $ajustes->only(ConfiguracionApp::IMAGENES);
        $ajustes->fill([
            'nombre' => trim($datos['nombre'] ?? '') ?: null,
            'lema' => trim($datos['lema'] ?? '') ?: null,
            'color_marca' => strtoupper($datos['colorMarca']),
            'color_acento' => strtoupper($datos['colorAcento']),
            // En el orden de siempre, no en el que se marcaron.
            'atenciones' => array_values(array_intersect(array_keys(ConfiguracionApp::ATENCIONES), $datos['atenciones'])),
            'medios_pago' => array_values(array_intersect(array_column(MedioPago::cases(), 'value'), $datos['medios'])),
            'nota_venta' => $this->notaVenta,
            'dictado' => $this->dictado,
            'pedir_nombre' => $this->pedirNombre,
            'sugerir_bebidas' => $this->sugerirBebidas,
            'mensaje_ticket' => trim($datos['mensajeTicket'] ?? '') ?: null,
        ]);

        foreach (ConfiguracionApp::IMAGENES as $campo) {
            if ($this->imagenes[$campo] ?? null) {
                $ajustes->{$campo} = $this->imagenes[$campo]->store($empresa->rutaArchivo('app'), 'local');
            } elseif ($this->quitar[$campo] ?? false) {
                $ajustes->{$campo} = null;
            }
        }

        $ajustes->save();
        Auditoria::registrar('app.configurada', $ajustes, null, $ajustes->only($ajustes->getFillable()));
        Storage::disk('local')->delete(array_values(array_filter(array_diff_assoc($antes, $ajustes->only(ConfiguracionApp::IMAGENES)))));

        $this->reset('imagenes', 'quitar');
        session()->flash('aviso', 'Guardado. Los celulares lo toman en menos de un minuto.');
    }

    /**
     * @return array<string, mixed>
     */
    public function with(ComprobantesDeApp $comprobantes): array
    {
        $ajustes = ConfiguracionApp::actual();
        $empresa = auth()->user()->empresa;
        $servidor = request()->getSchemeAndHttpHost().request()->getBaseUrl();

        return [
            'empresa' => $empresa,
            'actuales' => collect(ConfiguracionApp::IMAGENES)->mapWithKeys(fn (string $campo): array => [$campo => $ajustes->urlImagen($campo, $servidor)])->all(),
            'emite' => count($comprobantes->permitidos(new ConfiguracionApp(['nota_venta' => false]))) > 1,
        ];
    }

    /**
     * Fórmula de las pautas de accesibilidad web (WCAG).
     */
    private function contrasteConBlanco(string $color): float
    {
        [$rojo, $verde, $azul] = array_map(function (string $par): float {
            $canal = hexdec($par) / 255;

            return $canal <= 0.04045 ? $canal / 12.92 : (($canal + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));

        return 1.05 / (0.2126 * $rojo + 0.7152 * $verde + 0.0722 * $azul + 0.05);
    }
};
?>

@php
    $rotulos = [
        'logo' => ['Logo', 'Cuadrado se ve mejor.', 400],
        'portada' => ['Foto de portada', 'Horizontal. Sin foto, la portada usa tu color.', 1400],
        'qr_yape' => ['QR de Yape', 'La imagen que descargas de tu Yape.', 800],
        'qr_plin' => ['QR de Plin', 'La imagen que descargas de tu Plin.', 800],
    ];
    $vista = fn (string $campo): ?string => ($imagenes[$campo] ?? null) && ! $errors->has("imagenes.{$campo}") ? $imagenes[$campo]->temporaryUrl() : (($quitar[$campo] ?? false) ? null : $actuales[$campo]);
@endphp

<main class="pantalla">
    <div>
        <h1 class="titulo">App móvil</h1>
        <p class="text-tinta-suave">Cómo se ve y qué pregunta la app en los celulares de tu negocio. Los platos, precios y fotos se cambian en <a href="{{ route('admin.carta') }}" class="font-medium text-marca-700 underline">Editar carta</a>.</p>
    </div>

    <x-aviso />

    <form wire:submit="guardar" class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <div class="flex min-w-0 flex-col gap-6">
            <section class="flex flex-col gap-4 tarjeta p-5">
                <h2 class="subtitulo">Marca</h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-campo nombre="nombre" etiqueta="Nombre del negocio" maxlength="40" placeholder="{{ $empresa->nombre_comercial ?? $empresa->razon_social }}" ayuda="También sale en el ticket." />
                    <x-campo nombre="lema" etiqueta="Frase de inicio" maxlength="60" placeholder="¿Qué va a pedir?" />
                    <x-campo nombre="colorMarca" etiqueta="Color principal" ayuda="Botones y encabezados.">
                        <input id="colorMarca" type="color" wire:model="colorMarca" class="h-12 w-full cursor-pointer rounded-lg border border-borde-fuerte bg-superficie p-1">
                    </x-campo>
                    <x-campo nombre="colorAcento" etiqueta="Color de detalle" ayuda="Gráficos y adornos.">
                        <input id="colorAcento" type="color" wire:model="colorAcento" class="h-12 w-full cursor-pointer rounded-lg border border-borde-fuerte bg-superficie p-1">
                    </x-campo>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach (['logo', 'portada'] as $campo)
                        <x-imagen-app :campo="$campo" :rotulo="$rotulos[$campo]" :vista="$vista($campo)" :guardada="$actuales[$campo] !== null && ! $imagenes[$campo]" />
                    @endforeach
                </div>
            </section>

            <section class="flex flex-col gap-4 tarjeta p-5">
                <h2 class="subtitulo">Al tomar el pedido</h2>
                <fieldset class="flex flex-col">
                    <legend class="text-sm font-medium">Tipo de atención</legend>
                    @foreach (App\Models\ConfiguracionApp::ATENCIONES as $valor => $texto)
                        <label class="flex min-h-11 items-center gap-3"><input type="checkbox" wire:model="atenciones" value="{{ $valor }}" class="size-5"> {{ $texto }}</label>
                    @endforeach
                    <p class="text-sm text-tinta-tenue">Si marcas una sola, la app ya no lo pregunta.</p>
                    @error('atenciones')<p class="text-sm text-peligro" role="alert">{{ $message }}</p>@enderror
                </fieldset>
                <div class="flex flex-col">
                    <label class="flex min-h-11 items-center gap-3"><input type="checkbox" wire:model="pedirNombre" class="size-5"> Preguntar el nombre del cliente</label>
                    <label class="flex min-h-11 items-center gap-3"><input type="checkbox" wire:model="sugerirBebidas" class="size-5"> Ofrecer una bebida si el pedido no lleva</label>
                    <label class="flex min-h-11 items-center gap-3"><input type="checkbox" wire:model="dictado" class="size-5"> Permitir dictar el pedido</label>
                </div>
            </section>

            <section class="flex flex-col gap-4 tarjeta p-5">
                <h2 class="subtitulo">Al cobrar</h2>
                <fieldset class="flex flex-col">
                    <legend class="text-sm font-medium">Medios de pago</legend>
                    <div class="flex flex-wrap gap-x-6">
                        @foreach (App\Enums\MedioPago::cases() as $medio)
                            <label class="flex min-h-11 items-center gap-3"><input type="checkbox" wire:model="medios" value="{{ $medio->value }}" class="size-5"> {{ $medio->etiqueta() }}</label>
                        @endforeach
                    </div>
                    @error('medios')<p class="text-sm text-peligro" role="alert">{{ $message }}</p>@enderror
                </fieldset>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach (['qr_yape', 'qr_plin'] as $campo)
                        <x-imagen-app :campo="$campo" :rotulo="$rotulos[$campo]" :vista="$vista($campo)" :guardada="$actuales[$campo] !== null && ! $imagenes[$campo]" />
                    @endforeach
                </div>
                <div class="flex flex-col">
                    <p class="text-sm font-medium">Comprobantes</p>
                    @if ($emite)
                        <p>Boleta y factura: activas.</p>
                    @else
                        <p class="text-alerta-fuerte">Boleta y factura: falta completar los datos fiscales. Mientras tanto la app solo da nota de venta.
                            @can(App\Enums\Permiso::ConfigurarFacturacion->value)<a href="{{ route('admin.facturacion') }}" class="font-medium underline">Completar</a>@endcan
                        </p>
                    @endif
                    <label class="flex min-h-11 items-center gap-3"><input type="checkbox" wire:model="notaVenta" class="size-5"> Ofrecer también nota de venta</label>
                </div>
                <x-campo nombre="mensajeTicket" etiqueta="Mensaje al final del ticket" maxlength="120" placeholder="Gracias por su compra" />
            </section>

            <x-boton class="self-start" wire:loading.attr="disabled">Guardar cambios</x-boton>
        </div>

        <aside class="flex flex-col gap-2 lg:sticky lg:top-6" aria-label="Vista previa">
            <p class="text-sm font-medium">Así se verá</p>
            <div class="mx-auto w-64 overflow-hidden rounded-[2rem] border-8 border-tinta bg-[#F7F4EF] text-[#1F1A17]">
                <div class="relative flex h-40 flex-col justify-between bg-cover bg-center p-4 text-white" x-bind:style="{ backgroundColor: $wire.colorMarca }"
                    @if ($vista('portada')) style="background-image: linear-gradient(rgb(31 26 23 / .6), rgb(31 26 23 / .25), rgb(31 26 23 / .8)), url('{{ $vista('portada') }}')" @endif>
                    <div class="flex items-center gap-2">
                        @if ($vista('logo'))
                            <img src="{{ $vista('logo') }}" alt="" class="size-9 rounded-lg bg-white object-contain">
                        @endif
                        <span class="truncate font-titulo font-bold" x-text="$wire.nombre || @js($empresa->nombre_comercial ?? $empresa->razon_social)"></span>
                    </div>
                    <span class="font-titulo text-2xl leading-tight font-bold" x-text="$wire.lema || '¿Qué va a pedir?'"></span>
                </div>
                <div class="flex flex-col gap-3 p-4">
                    <span class="grid h-14 place-items-center rounded-xl font-semibold text-white" x-bind:style="{ backgroundColor: $wire.colorMarca }">Nuevo pedido</span>
                    <span class="flex h-11 items-center rounded-xl border border-[#E7DFD5] bg-white px-3 text-sm font-semibold">Caja</span>
                    <span class="h-2 rounded-full" x-bind:style="{ backgroundColor: $wire.colorAcento }"></span>
                </div>
            </div>
        </aside>
    </form>
</main>
