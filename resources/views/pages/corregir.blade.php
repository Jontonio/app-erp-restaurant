<?php

use App\Enums\EstadoSunat;
use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Enums\TipoDocumento;
use App\Exceptions\CajaRechazada;
use App\Exceptions\FacturacionRechazada;
use App\Livewire\Concerns\EligeLocal;
use App\Livewire\Concerns\PideDatosCliente;
use App\Models\Comprobante;
use App\Models\Correccion;
use App\Models\Devolucion;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Services\Acceso\AutorizacionPorPin;
use App\Services\Facturacion\CorregirComprobante;
use App\Services\Facturacion\EmitirNota;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Devuelve dinero o cambia los datos de una boleta o factura, de cualquier turno. La nota de
 * crédito o la baja las decide el servicio según lo que indique quien atiende.
 */
new #[Title('Devolver o corregir')] class extends Component
{
    use EligeLocal, PideDatosCliente;

    /** Serie y número, como "B001-123". */
    #[Url]
    public string $numero = '';

    /** devolver o cambiar. */
    public string $accion = '';

    /** si o no: ¿el cliente ya recibió el comprobante? */
    public string $entregado = '';

    /** todo o platos. */
    public string $alcance = 'todo';

    /** @var array<int, int|string|null> Unidades por línea del comprobante */
    public array $cantidades = [];

    /** @var array<string, ?string> Cuánto se devuelve por cada medio de pago */
    public array $medios = [];

    public string $motivo = '';

    public int|string|null $autorizaId = null;

    public string $pin = '';

    #[Locked]
    public ?int $hechaId = null;

    public function updatedLocalId(): void
    {
        $this->numero = '';
        $this->limpiar();
    }

    public function updatedNumero(): void
    {
        $this->limpiar();
    }

    public function updatedAccion(): void
    {
        $this->resetErrorBag();
        $comprobante = $this->comprobante();

        if ($this->accion === 'cambiar' && $comprobante !== null) {
            $this->documento = $comprobante->tipo_documento->value;
            $this->clienteTipo = $comprobante->cliente_tipo->value;
            $this->clienteDocumento = $comprobante->cliente_numero;
            $this->clienteNombre = $comprobante->cliente_nombre;
            $this->clienteDireccion = (string) $comprobante->cliente_direccion;
            // Si se escribe otro número, el nombre anterior se borra solo.
            $this->clienteRecordado = true;
        }

        $this->proponerMedios();
    }

    public function updatedAlcance(): void
    {
        $this->cantidades = [];
        $this->proponerMedios();
    }

    public function updatedCantidades(): void
    {
        $this->proponerMedios();
    }

    public function corregir(CorregirComprobante $corregir, AutorizacionPorPin $autorizacion): void
    {
        Gate::authorize(Permiso::OperarCaja->value);
        $turno = $this->turno() ?? abort(409, 'Abre tu turno para corregir.');
        $comprobante = $this->comprobante() ?? abort(404);
        $sinTramite = $this->sinTramite($comprobante);
        $conPin = ! Gate::allows(Permiso::GestionarCajas->value);
        $datos = $this->validate([
            'accion' => ['required', Rule::in(['devolver', 'cambiar'])],
            'entregado' => [Rule::requiredIf(! $sinTramite), Rule::in(['', 'si', 'no'])],
            'alcance' => ['required', Rule::in(['todo', 'platos'])],
            'cantidades' => ['array'],
            'cantidades.*' => ['nullable', 'integer', 'min:0', 'max:999'],
            'medios' => ['array'],
            'medios.*' => ['nullable', 'string', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'motivo' => ['required', 'string', 'min:3', 'max:200'],
            ...($this->accion === 'cambiar' ? $this->reglasDelDocumento() : []),
            'autorizaId' => [Rule::requiredIf($conPin), 'nullable', 'integer'],
            'pin' => [Rule::requiredIf($conPin), 'nullable', 'string', 'max:12'],
        ], [
            'accion.required' => 'Elige qué necesitas hacer.',
            'entregado.required' => 'Indica si el cliente ya lo recibió.',
            'medios.*.regex' => 'Escribe los montos en soles, con hasta dos decimales.',
        ]);
        $autoriza = $conPin ? $autorizacion->verificar($this->localElegido(), (int) $datos['autorizaId'], $datos['pin']) : auth()->user();

        try {
            $correccion = $this->accion === 'devolver'
                ? $corregir->devolver($comprobante, $turno, $this->elegidas(), $this->entregado === 'si', array_filter($this->medios, filled(...)), $datos['motivo'], auth()->user(), $autoriza)
                : $corregir->reemplazar($comprobante, $turno, TipoDocumento::from($datos['documento']), $this->cliente(), $this->entregado === 'si', $datos['motivo'], auth()->user(), $autoriza);
        } catch (FacturacionRechazada|CajaRechazada $e) {
            $this->reset('pin');
            $this->addError('correccion', $e->getMessage());

            return;
        }

        $this->limpiar();
        $this->numero = '';
        $this->hechaId = $correccion->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function with(EmitirNota $notas): array
    {
        $local = $this->localElegido();
        $comprobante = $this->comprobante();
        $anulado = $comprobante?->anulacion !== null;
        $gestiona = Gate::allows(Permiso::GestionarCajas->value);

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'turno' => $this->turno(),
            'comprobante' => $comprobante,
            'anulado' => $anulado,
            'sinTramite' => $comprobante !== null && $this->sinTramite($comprobante),
            'quedan' => $comprobante === null ? [] : $notas->quedan($comprobante),
            'importe' => $comprobante === null || $anulado ? '0.00' : $this->importe($comprobante),
            'autorizadores' => $comprobante !== null && ! $gestiona ? app(AutorizacionPorPin::class)->autorizadores($local) : [],
            'gestiona' => $gestiona,
            'hecha' => $this->hechaId === null ? null : Correccion::with('comprobante', 'nota', 'reemplazo', 'devoluciones')->find($this->hechaId),
        ];
    }

    private function turno(): ?TurnoCaja
    {
        /** @var User $user */
        $user = auth()->user();

        return TurnoCaja::de($user, $this->localElegido());
    }

    private function comprobante(): ?Comprobante
    {
        if (preg_match('/^\s*([BF][A-Z0-9]{3})\s*-\s*0*(\d{1,8})\s*$/i', $this->numero, $partes) !== 1) {
            return null;
        }

        return Comprobante::where('local_id', $this->localElegido()->id)
            ->whereIn('tipo_documento', [TipoDocumento::Boleta, TipoDocumento::Factura])
            ->where('serie', mb_strtoupper($partes[1]))
            ->where('numero', (int) $partes[2])
            ->with('items', 'envioSunat', 'anulacion', 'correcciones.nota', 'venta.pagos')
            ->first();
    }

    /**
     * SUNAT no lo aceptó: da igual si el cliente lo recibió.
     */
    private function sinTramite(Comprobante $comprobante): bool
    {
        return in_array($comprobante->envioSunat?->estado, [EstadoSunat::Rechazado, EstadoSunat::Vencido], true);
    }

    /**
     * @return ?array<int, int> Nulo si es todo lo que queda
     */
    private function elegidas(): ?array
    {
        return $this->alcance === 'todo' ? null : array_map(intval(...), $this->cantidades);
    }

    private function importe(Comprobante $comprobante): string
    {
        try {
            return EmitirNota::total(app(EmitirNota::class)->lineas($comprobante, $this->elegidas()));
        } catch (FacturacionRechazada) {
            return '0.00';
        }
    }

    /**
     * Propone devolver por donde se pagó, y en efectivo lo que no alcance.
     */
    private function proponerMedios(): void
    {
        $this->medios = [];
        $comprobante = $this->comprobante();

        if ($comprobante === null || $this->accion !== 'devolver') {
            return;
        }

        $falta = $this->importe($comprobante);
        $devuelto = Devolucion::porMedio(Devolucion::whereIn('correccion_id', Correccion::where('venta_id', $comprobante->venta_id)->select('id')));

        foreach ($comprobante->venta->pagos->groupBy(fn ($pago): string => $pago->medio->value) as $medio => $pagos) {
            $queda = bcsub($pagos->reduce(fn (string $suma, $pago): string => bcadd($suma, $pago->monto, 2), '0.00'), $devuelto[$medio], 2);
            $monto = bccomp($queda, $falta, 2) > 0 ? $falta : $queda;

            if (bccomp($monto, '0', 2) > 0) {
                $this->medios[$medio] = $monto;
                $falta = bcsub($falta, $monto, 2);
            }
        }

        if (bccomp($falta, '0', 2) > 0) {
            $this->medios[MedioPago::Efectivo->value] = bcadd($this->medios[MedioPago::Efectivo->value] ?? '0', $falta, 2);
        }
    }

    private function limpiar(): void
    {
        $this->resetErrorBag();
        $this->reset('accion', 'entregado', 'alcance', 'cantidades', 'medios', 'motivo', 'autorizaId', 'pin', 'hechaId', 'clienteNombre', 'clienteDocumento', 'clienteDireccion', 'documento', 'clienteTipo', 'clienteRecordado');
    }
};
?>

@php($soles = fn ($monto) => 'S/ '.number_format((float) $monto, 2))
@php($opcion = 'flex min-h-11 items-center gap-2 rounded-lg border px-3 text-sm')

<main class="mx-auto flex max-w-2xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Devolver o corregir · {{ $local->nombre }}</h1>
            <a href="{{ route('caja', ['local' => $local->id]) }}" class="inline-flex min-h-11 items-center text-amber-800 underline">Volver a Caja</a>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    @if ($hecha)
        <section class="flex flex-col gap-1 rounded-xl border border-green-300 bg-green-50 p-5" role="status">
            <h2 class="text-lg font-semibold">{{ $hecha->anula ? "{$hecha->comprobante->codigo()} quedó anulada" : "Se corrigió {$hecha->comprobante->codigo()}" }}</h2>
            @foreach ($hecha->devoluciones as $devolucion)
                <p wire:key="hecha-{{ $devolucion->id }}" class="text-lg font-semibold">Devuelve {{ $soles($devolucion->monto) }} en {{ mb_strtolower($devolucion->medio->etiqueta()) }}.</p>
            @endforeach
            @if ($hecha->nota)
                <p>Nota de crédito {{ $hecha->nota->codigo() }}: <a href="{{ $hecha->nota->enlace() }}" target="_blank" class="text-amber-800 underline">ver PDF</a>. Entrégasela al cliente.</p>
            @elseif ($hecha->tipo === App\Enums\TipoCorreccion::Baja)
                <p>La baja se comunica sola a SUNAT.</p>
            @endif
            @if ($hecha->reemplazo)
                <p>{{ $hecha->reemplazo->tipo_documento->nombreCorto() }} nueva {{ $hecha->reemplazo->codigo() }}: <a href="{{ $hecha->reemplazo->enlace() }}" target="_blank" class="text-amber-800 underline">ver PDF</a>.</p>
            @endif
        </section>
    @endif

    @if (! $turno)
        <p class="rounded-xl border border-stone-200 bg-white p-5">Abre tu turno en Caja: el dinero que se devuelve sale de ahí.</p>
    @else
        <section class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
            <x-campo nombre="numero" etiqueta="Número de la boleta o factura">
                <input id="numero" type="search" wire:model.live.debounce.400ms="numero" placeholder="B001-123" autocomplete="off" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
            </x-campo>
            @if ($comprobante)
                <div class="text-sm">
                    <p class="text-base font-semibold">{{ $comprobante->codigo() }} · {{ $soles($comprobante->total) }}</p>
                    <p class="text-stone-600">{{ $comprobante->emitido_at->format('d/m/Y H:i') }} · {{ $comprobante->cliente_nombre }}{{ $comprobante->cliente_numero === '' ? '' : " · {$comprobante->cliente_numero}" }}</p>
                    @foreach ($comprobante->correcciones as $anterior)
                        <p wire:key="anterior-{{ $anterior->id }}" class="text-red-700">{{ $anterior->anula ? 'Anulada' : 'Devolución parcial' }} el {{ $anterior->created_at->format('d/m/Y') }}{{ $anterior->nota ? " con {$anterior->nota->codigo()} por {$soles($anterior->nota->total)}" : '' }}: {{ $anterior->motivo }}</p>
                    @endforeach
                    @if ($sinTramite && ! $anulado)
                        <p class="mt-2 rounded-lg bg-amber-50 p-3">SUNAT no la aceptó, así que no vale. Emite otra o devuelve el dinero.</p>
                    @endif
                </div>
            @elseif (trim($numero) !== '')
                <p class="text-sm text-stone-600">No hay una boleta o factura con ese número en este local.</p>
            @endif
        </section>

        @if ($comprobante && ! $anulado)
            <form wire:submit="corregir" class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5">
                <fieldset class="grid gap-2 sm:grid-cols-2">
                    <legend class="mb-1 text-sm font-medium">Qué necesitas</legend>
                    @foreach (['devolver' => 'Devolver dinero', 'cambiar' => $sinTramite ? 'Emitir otro comprobante' : 'Cambiar el cliente o el documento'] as $valor => $etiqueta)
                        <label wire:key="accion-{{ $valor }}" @class([$opcion, 'border-amber-600 bg-amber-50' => $accion === $valor, 'border-stone-300' => $accion !== $valor])>
                            <input type="radio" wire:model.live="accion" value="{{ $valor }}"> {{ $etiqueta }}
                        </label>
                    @endforeach
                </fieldset>
                @error('accion')
                    <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                @enderror

                @if ($accion !== '')
                    @unless ($sinTramite)
                        <fieldset class="grid gap-2 sm:grid-cols-2">
                            <legend class="mb-1 text-sm font-medium">¿El cliente ya recibió {{ $comprobante->codigo() }}, impresa o por WhatsApp?</legend>
                            @foreach (['si' => 'Sí, ya la recibió', 'no' => 'No se le entregó'] as $valor => $etiqueta)
                                <label wire:key="entregado-{{ $valor }}" @class([$opcion, 'border-amber-600 bg-amber-50' => $entregado === $valor, 'border-stone-300' => $entregado !== $valor])>
                                    <input type="radio" wire:model.live="entregado" value="{{ $valor }}"> {{ $etiqueta }}
                                </label>
                            @endforeach
                        </fieldset>
                        @error('entregado')
                            <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                        @enderror
                        @if ($entregado !== '')
                            <p class="text-sm text-stone-600">{{ $entregado === 'si' ? 'Se emite una nota de crédito.' : 'Se da de baja entera ante SUNAT. Si tienes el papel, guárdalo.' }}</p>
                        @endif
                    @endunless
                @endif

                @if ($accion === 'devolver')
                    <fieldset class="grid gap-2 sm:grid-cols-2">
                        <legend class="mb-1 text-sm font-medium">Cuánto</legend>
                        @foreach (['todo' => 'Todo', 'platos' => 'Algunos platos'] as $valor => $etiqueta)
                            <label wire:key="alcance-{{ $valor }}" @class([$opcion, 'border-amber-600 bg-amber-50' => $alcance === $valor, 'border-stone-300' => $alcance !== $valor])>
                                <input type="radio" wire:model.live="alcance" value="{{ $valor }}"> {{ $etiqueta }}
                            </label>
                        @endforeach
                    </fieldset>

                    @if ($alcance === 'platos')
                        <ul class="flex flex-col divide-y divide-stone-200 text-sm">
                            @foreach ($comprobante->items as $item)
                                <li wire:key="linea-{{ $item->id }}" class="flex items-center justify-between gap-3 py-2">
                                    <span>
                                        <span class="block font-medium">{{ $item->descripcion }}</span>
                                        <span class="block text-stone-600">{{ $soles($item->neto()) }} por {{ $item->cantidad }} · se pueden devolver {{ $quedan[$item->id] }}</span>
                                    </span>
                                    <input type="number" aria-label="Cuántos {{ $item->descripcion }}" wire:model.live.debounce.400ms="cantidades.{{ $item->id }}" min="0" max="{{ $quedan[$item->id] }}" inputmode="numeric" placeholder="0" @disabled($quedan[$item->id] === 0) class="min-h-11 w-20 rounded-lg border border-stone-300 px-3">
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <fieldset class="flex flex-col gap-2 border-t border-stone-200 pt-3">
                        <legend class="sr-only">Por dónde se devuelve</legend>
                        <p class="flex justify-between text-xl font-semibold"><span>A devolver</span><span>{{ $soles($importe) }}</span></p>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach (App\Enums\MedioPago::cases() as $medio)
                                <label wire:key="medio-{{ $medio->value }}" class="flex flex-col gap-1 text-sm font-medium">
                                    {{ $medio->etiqueta() }} (S/)
                                    <input wire:model="medios.{{ $medio->value }}" inputmode="decimal" placeholder="0.00" class="min-h-11 rounded-lg border border-stone-300 px-3 font-normal">
                                </label>
                            @endforeach
                        </div>
                        @error('medios.*')
                            <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                        @enderror
                        <p class="text-sm text-stone-600">Sale de tu turno de hoy. El stock no cambia. Lo de tarjeta, Yape o Plin lo devuelves tú desde su aplicación.</p>
                    </fieldset>
                @elseif ($accion === 'cambiar')
                    <x-datos-comprobante :$documento :$clienteTipo :total="$comprobante->total" :opciones="[App\Enums\TipoDocumento::Boleta, App\Enums\TipoDocumento::Factura]" />
                    <p class="text-sm text-stone-600">Se emite otro comprobante por la misma venta. No se cobra ni se devuelve nada.</p>
                @endif

                @if ($accion !== '')
                    <x-campo nombre="motivo" etiqueta="Motivo" placeholder="{{ $accion === 'devolver' ? 'El pollo llegó frío' : 'El RUC era de otra empresa' }}" />
                    @unless ($gestiona)
                        <x-campo nombre="autorizaId" etiqueta="Autoriza">
                            <select id="autorizaId" wire:model="autorizaId" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                                <option value="">Elige…</option>
                                @foreach ($autorizadores as $autorizador)
                                    <option value="{{ $autorizador->id }}">{{ $autorizador->name }}</option>
                                @endforeach
                            </select>
                        </x-campo>
                        <x-campo nombre="pin" etiqueta="PIN" type="password" inputmode="numeric" autocomplete="off" />
                    @endunless
                    @error('correccion')
                        <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                    @enderror
                    <x-boton wire:loading.attr="disabled" wire:confirm="¿Seguro? No se puede deshacer.">{{ $accion === 'devolver' ? "Devolver {$soles($importe)}" : 'Emitir el nuevo' }}</x-boton>
                @endif
            </form>
        @endif
    @endif
</main>
