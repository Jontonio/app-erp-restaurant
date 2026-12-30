<?php

use App\Enums\EstadoPedido;
use App\Enums\Permiso;
use App\Enums\Rol;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Services\Facturacion\AvisosSunat;
use App\Services\Impresion\EstadoImpresion;
use App\Services\Reportes\ReporteGerencial;
use App\Support\Menu;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Cada rol va directo a su pantalla: mesas, caja, cocina o stock. El dueño y el
 * administrador ven cómo va el día en su local.
 */
new #[Title('Inicio')] class extends Component
{
    use EligeLocal;

    private const PLATOS = 5;

    public function mount(): void
    {
        $destino = match (auth()->user()->rol()) {
            Rol::Mozo => 'mesas',
            Rol::Cajero => 'caja',
            Rol::Cocina => 'cocina',
            Rol::Almacenero => 'stock',
            default => null,
        };

        if ($destino !== null) {
            $this->redirectRoute($destino);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(Menu $menu): array
    {
        $usuario = auth()->user();
        $locales = $this->locales();
        $verDia = $locales->isNotEmpty() && Gate::allows(Permiso::VerReportes->value);

        return [
            'usuario' => $usuario,
            'opcionesLocales' => $locales,
            'grupos' => $menu->grupos($usuario),
            'local' => $verDia ? $this->localElegido() : null,
            ...($verDia ? $this->dia($this->localElegido()) : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function dia(Local $local): array
    {
        $hoy = CarbonImmutable::today();
        $reporte = new ReporteGerencial($local, $hoy, $hoy);
        $cuentas = Pedido::where('local_id', $local->id)->whereIn('estado', [EstadoPedido::Abierto, EstadoPedido::PorCobrar])->get();
        $mesas = Mesa::where('local_id', $local->id)->where('activo', true)->get(['id', 'pedido_actual_id']);

        return [
            'hoy' => $hoy,
            'resumen' => $reporte->resumen(),
            'ayer' => (new ReporteGerencial($local, $hoy->subDay(), $hoy->subDay()))->resumen()['total'],
            'platos' => array_slice($reporte->porPlato(), 0, self::PLATOS),
            'cuentas' => $cuentas->count(),
            'porCobrar' => $cuentas->reduce(fn (string $suma, Pedido $pedido): string => bcadd($suma, (string) $pedido->pendiente(), 2), '0.00'),
            'mesas' => $mesas->count(),
            'ocupadas' => $mesas->whereNotNull('pedido_actual_id')->count(),
            'avisosSunat' => app(AvisosSunat::class)->del($local),
            'impresion' => app(EstadoImpresion::class)->de($local),
        ];
    }
};
?>

@php($soles = fn ($monto) => 'S/ '.number_format((float) $monto, 2))

<main wire:poll.60s class="pantalla">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="titulo">Hola, {{ $usuario->name }}</h1>
            <p class="text-tinta-suave">
                {{ $usuario->rol()?->etiqueta() ?? 'Sin rol asignado' }} · {{ $local?->nombre ?? ($opcionesLocales->pluck('nombre')->join(', ') ?: 'Sin locales asignados') }}
                @if ($local)
                    · {{ $hoy->translatedFormat('l j \d\e F') }}
                @endif
            </p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    @if ($local)
        @if ($impresion['problema'])
            <p class="aviso aviso-peligro" role="alert">
                <x-icono nombre="alerta" class="mt-0.5" />
                <span>{{ $impresion['problema'] }} <a href="{{ route('impresion', ['local' => $local->id]) }}" class="underline">Ver la cola</a></span>
            </p>
        @endif
        <x-avisos-sunat :avisos="$avisosSunat" :local="$local" />

        <div class="grid gap-4 lg:grid-cols-3">
            <section class="sobre-marca flex flex-col justify-between gap-6 overflow-hidden rounded-xl bg-marca-900 text-white" aria-labelledby="ventas-hoy">
                <div class="p-6 pb-0">
                    <h2 id="ventas-hoy" class="font-medium text-marca-100">Vendido hoy</h2>
                    <p class="mt-1 font-titulo text-4xl leading-tight font-bold">{{ $soles($resumen['total']) }}</p>
                    <p class="mt-2 text-sm text-marca-100">{{ $resumen['ventas'] }} {{ $resumen['ventas'] === 1 ? 'venta' : 'ventas' }} · ayer {{ $soles($ayer) }}</p>
                </div>
                <div>
                    <a href="{{ route('reportes', ['local' => $local->id]) }}" class="mx-3 mb-3 inline-flex min-h-11 items-center gap-2 rounded-lg px-3 font-medium text-aji-300 hover:bg-white/10">Ver reportes <x-icono nombre="derecha" class="size-4" /></a>
                    <div class="greca" aria-hidden="true"></div>
                </div>
            </section>

            <section class="tarjeta flex flex-col p-5" aria-labelledby="en-curso">
                <h2 id="en-curso" class="subtitulo">En curso ahora</h2>
                <dl class="mt-2 flex grow flex-col justify-around divide-y divide-borde">
                    <div class="flex items-baseline justify-between gap-3 py-3">
                        <dt class="text-tinta-suave">Mesas ocupadas</dt>
                        <dd class="cifra">{{ $ocupadas }}<span class="text-base font-normal text-tinta-suave"> de {{ $mesas }}</span></dd>
                    </div>
                    <div class="flex items-baseline justify-between gap-3 py-3">
                        <dt class="text-tinta-suave">Cuentas abiertas</dt>
                        <dd class="cifra">{{ $cuentas }}</dd>
                    </div>
                    <div class="flex items-baseline justify-between gap-3 py-3">
                        <dt class="text-tinta-suave">Falta cobrar</dt>
                        <dd class="cifra">{{ $soles($porCobrar) }}</dd>
                    </div>
                </dl>
            </section>

            <section class="tarjeta p-5" aria-labelledby="mas-vendidos">
                <h2 id="mas-vendidos" class="subtitulo">Lo más vendido hoy</h2>
                @if ($platos)
                    @php($mayor = max(1, (float) $platos[0]['importe']))
                    <ol class="mt-3 flex flex-col gap-3">
                        @foreach ($platos as $plato)
                            <li wire:key="plato-{{ $loop->index }}">
                                <p class="flex justify-between gap-3 text-sm"><span class="truncate font-medium">{{ $plato['cantidad'] }} × {{ $plato['plato'] }}</span> <span class="shrink-0 tabular-nums">{{ $soles($plato['importe']) }}</span></p>
                                <div class="mt-1 h-2 rounded-sm bg-marca-100" aria-hidden="true"><div class="h-2 rounded-sm bg-marca-700" style="width: {{ round((float) $plato['importe'] / $mayor * 100) }}%"></div></div>
                            </li>
                        @endforeach
                    </ol>
                @else
                    <p class="mt-2 text-tinta-suave">Aparecerá con la primera venta del día.</p>
                @endif
            </section>
        </div>
    @endif

    @if ($grupos)
        <section class="flex flex-col gap-3" aria-labelledby="areas">
            <h2 id="areas" class="subtitulo">Todas las áreas</h2>
            <div class="tarjeta grid gap-x-6 gap-y-5 p-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                @foreach ($grupos as $grupo => $enlaces)
                    <div>
                        <h3 class="border-b border-borde px-2 pb-2 text-sm font-semibold text-marca-700">{{ $grupo }}</h3>
                        <ul class="pt-1">
                            @foreach ($enlaces as $enlace)
                                <li><a href="{{ route($enlace['ruta']) }}" class="flex min-h-11 items-center gap-3 rounded-lg px-2 hover:bg-marca-50"><x-icono :nombre="$enlace['icono']" class="size-5 text-marca-700" /> {{ $enlace['texto'] }}</a></li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</main>
