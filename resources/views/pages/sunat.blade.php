<?php

use App\Enums\EstadoSunat;
use App\Enums\Permiso;
use App\Exceptions\FacturacionRechazada;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Correccion;
use App\Models\EnvioSunat;
use App\Services\Facturacion\AvisosSunat;
use App\Services\Facturacion\EnviarASunat;
use App\Services\Facturacion\EnviarBajas;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Boletas y facturas del local y lo que respondió SUNAT.
 */
new #[Title('Envíos a SUNAT')] class extends Component
{
    use EligeLocal, WithPagination;

    private const BAJAS = 30;

    #[Url]
    public string $estado = '';

    public function updated(): void
    {
        $this->resetPage();
    }

    public function reintentar(int $id, EnviarASunat $enviar): void
    {
        $envio = $this->envio($id);

        try {
            $enviar->reintentar($envio);
            session()->flash('aviso', "La {$envio->comprobante->codigo()} se está enviando otra vez, con el mismo número.");
        } catch (FacturacionRechazada $rechazo) {
            $this->addError('envio', $rechazo->getMessage());
        }
    }

    public function reintentarBaja(int $id, EnviarBajas $bajas): void
    {
        $baja = $this->baja($id);

        try {
            $bajas->reintentar($baja);
            session()->flash('aviso', "La baja de {$baja->comprobante->codigo()} sale otra vez en unos minutos.");
        } catch (FacturacionRechazada $rechazo) {
            $this->addError('envio', $rechazo->getMessage());
        }
    }

    public function constanciaBaja(int $id): StreamedResponse
    {
        $resumen = $this->baja($id)->resumen;
        $cdr = $resumen?->cdr ?? abort(404);

        return response()->streamDownload(function () use ($cdr): void {
            echo base64_decode($cdr);
        }, "R-{$resumen->codigo()}.zip", ['Content-Type' => 'application/zip']);
    }

    public function constancia(int $id): StreamedResponse
    {
        $envio = $this->envio($id);
        $cdr = $envio->cdr ?? $envio->resumen?->cdr ?? abort(404);

        return response()->streamDownload(function () use ($cdr): void {
            echo base64_decode($cdr);
        }, 'R-'.($envio->cdr === null ? $envio->resumen->codigo() : $envio->comprobante->codigo()).'.zip', ['Content-Type' => 'application/zip']);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(AvisosSunat $avisos): array
    {
        $local = $this->localElegido();
        $estado = EstadoSunat::tryFrom($this->estado);

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'avisos' => $avisos->del($local),
            'cuentas' => EnvioSunat::where('local_id', $local->id)->toBase()->selectRaw('estado, count(*) as cuantos')->groupBy('estado')->pluck('cuantos', 'estado'),
            'bajas' => Correccion::where('local_id', $local->id)
                ->whereNotNull('estado')
                ->when($estado, fn ($query) => $query->where('estado', $estado))
                ->with([
                    'comprobante:id,empresa_id,local_id,tipo_documento,serie,numero,emitido_at,cliente_nombre,total',
                    'resumen' => fn ($query) => $query->select(['id', 'empresa_id', 'tipo', 'generado', 'correlativo'])->selectRaw('cdr is not null as con_constancia'),
                ])
                ->latest('id')
                ->limit(self::BAJAS)
                ->get(),
            // Sin los archivos: pesan y la lista no los usa.
            'envios' => EnvioSunat::where('local_id', $local->id)
                ->when($estado, fn ($query) => $query->where('estado', $estado))
                ->select(['id', 'empresa_id', 'local_id', 'comprobante_id', 'resumen_id', 'prueba', 'estado', 'intentos', 'codigo', 'mensaje', 'observaciones', 'proximo_at', 'vence_at', 'respondido_at'])
                ->selectRaw('cdr is not null as con_constancia')
                ->with([
                    'comprobante:id,empresa_id,local_id,tipo_documento,serie,numero,emitido_at,cliente_nombre,total',
                    'comprobante.origen:id,empresa_id,nota_id',
                    'comprobante.anulacion:id,empresa_id,comprobante_id',
                    'resumen' => fn ($query) => $query->select(['id', 'empresa_id', 'tipo', 'generado', 'correlativo'])->selectRaw('cdr is not null as con_constancia'),
                ])
                ->latest('id')
                ->paginate(30),
        ];
    }

    private function baja(int $id): Correccion
    {
        Gate::authorize(Permiso::GestionarCajas->value);
        $this->resetErrorBag();

        return Correccion::where('local_id', $this->localElegido()->id)->whereNotNull('estado')->findOrFail($id);
    }

    private function envio(int $id): EnvioSunat
    {
        Gate::authorize(Permiso::GestionarCajas->value);
        $this->resetErrorBag();

        return EnvioSunat::where('local_id', $this->localElegido()->id)->findOrFail($id);
    }
};
?>

<main wire:poll.10s class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Envíos a SUNAT · {{ $local->nombre }}</h1>
            <p class="text-stone-600">Se mandan solos. Aquí ves qué respondió SUNAT.</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <x-aviso />
    <x-avisos-sunat :$avisos :$local :enlace="false" />

    @error('envio')
        <p class="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-red-900" role="alert">{{ $message }}</p>
    @enderror

    <fieldset class="flex flex-wrap gap-2">
        <legend class="sr-only">Mostrar</legend>
        <label @class(['flex min-h-11 items-center gap-2 rounded-lg border px-3 text-sm', 'border-amber-600 bg-amber-50' => $estado === '', 'border-stone-300 bg-white' => $estado !== ''])>
            <input type="radio" wire:model.live="estado" value=""> Todos ({{ $cuentas->sum() }})
        </label>
        @foreach (App\Enums\EstadoSunat::cases() as $opcion)
            <label wire:key="estado-{{ $opcion->value }}" @class(['flex min-h-11 items-center gap-2 rounded-lg border px-3 text-sm', 'border-amber-600 bg-amber-50' => $estado === $opcion->value, 'border-stone-300 bg-white' => $estado !== $opcion->value])>
                <input type="radio" wire:model.live="estado" value="{{ $opcion->value }}"> {{ $opcion->etiqueta() }} ({{ $cuentas->get($opcion->value, 0) }})
            </label>
        @endforeach
    </fieldset>

    <section class="rounded-xl border border-stone-200 bg-white px-5">
        <ul class="flex flex-col divide-y divide-stone-200">
            @forelse ($envios as $envio)
                @php($pendiente = $envio->estado === App\Enums\EstadoSunat::Pendiente)
                <li wire:key="envio-{{ $envio->id }}" class="flex flex-wrap items-center gap-3 py-3">
                    <div class="min-w-0 grow basis-64">
                        <p class="font-medium">{{ $envio->comprobante->codigo() }} · S/ {{ $envio->comprobante->total }}@if ($envio->prueba) <span class="text-sm font-normal text-stone-600">(prueba)</span>@endif</p>
                        <p class="text-sm text-stone-600">{{ $envio->comprobante->emitido_at->format('d/m/Y H:i') }} · {{ $envio->comprobante->cliente_nombre }}</p>
                        @if ($envio->mensaje)
                            <p @class(['text-sm break-words', 'text-stone-600' => $pendiente || $envio->estado === App\Enums\EstadoSunat::Aceptado, 'text-red-700' => in_array($envio->estado, App\Enums\EstadoSunat::conProblema(), true)])>{{ $envio->mensaje }}{{ $envio->codigo ? " (código {$envio->codigo})" : '' }}</p>
                        @endif
                        @foreach ($envio->observaciones ?? [] as $i => $observacion)
                            <p wire:key="observacion-{{ $envio->id }}-{{ $i }}" class="text-sm break-words text-amber-800">Observación: {{ $observacion }}</p>
                        @endforeach
                        @if ($pendiente)
                            <p class="text-sm text-stone-600">Último día: {{ $envio->vence_at->format('d/m/Y') }}@if ($envio->intentos) · {{ $envio->intentos === 1 ? '1 intento' : "{$envio->intentos} intentos" }}@endif</p>
                        @endif
                    </div>
                    <span @class([
                        'rounded-full px-3 py-1 text-sm font-medium',
                        'bg-green-100 text-green-900' => $envio->estado === App\Enums\EstadoSunat::Aceptado,
                        'bg-amber-100 text-amber-900' => $pendiente,
                        'bg-red-100 text-red-900' => in_array($envio->estado, App\Enums\EstadoSunat::conProblema(), true),
                    ])>{{ $envio->estado->etiqueta() }}</span>
                    @if ($envio->con_constancia || $envio->resumen?->con_constancia)
                        <button type="button" wire:click="constancia({{ $envio->id }})" class="min-h-11 px-2 text-amber-800 underline">Constancia</button>
                    @endif
                    @if (($pendiente && $envio->resumen_id === null) || $envio->estado === App\Enums\EstadoSunat::Revisar)
                        <x-boton type="button" tipo="secundario" wire:click="reintentar({{ $envio->id }})" wire:loading.attr="disabled">Enviar ahora</x-boton>
                    @endif
                    @if (in_array($envio->estado, [App\Enums\EstadoSunat::Rechazado, App\Enums\EstadoSunat::Vencido], true) && $envio->comprobante->origen === null && $envio->comprobante->anulacion === null)
                        <a href="{{ route('caja.corregir', ['local' => $local->id, 'numero' => $envio->comprobante->codigo()]) }}" class="inline-flex min-h-11 items-center px-2 text-amber-800 underline">Emitir otro</a>
                    @endif
                </li>
            @empty
                <li class="py-4 text-stone-600">No hay comprobantes para mostrar.</li>
            @endforelse
        </ul>
    </section>

    {{ $envios->links() }}

    @if ($bajas->isNotEmpty())
        <section class="rounded-xl border border-stone-200 bg-white px-5">
            <h2 class="pt-4 text-lg font-semibold">Bajas</h2>
            <ul class="flex flex-col divide-y divide-stone-200">
                @foreach ($bajas as $baja)
                    @php($conProblema = in_array($baja->estado, App\Enums\EstadoSunat::conProblema(), true))
                    <li wire:key="baja-{{ $baja->id }}" class="flex flex-wrap items-center gap-3 py-3">
                        <div class="min-w-0 grow basis-64">
                            <p class="font-medium">Baja de {{ $baja->comprobante->codigo() }} · S/ {{ $baja->comprobante->total }}</p>
                            <p class="text-sm text-stone-600">{{ $baja->created_at->format('d/m/Y H:i') }} · {{ $baja->motivo }}</p>
                            @if ($baja->mensaje)
                                <p @class(['text-sm break-words', 'text-red-700' => $conProblema, 'text-stone-600' => ! $conProblema])>{{ $baja->mensaje }}{{ $baja->codigo ? " (código {$baja->codigo})" : '' }}</p>
                            @elseif ($baja->estado === App\Enums\EstadoSunat::Pendiente)
                                <p class="text-sm text-stone-600">Sale cuando SUNAT acepte el comprobante. Último día: {{ $baja->vence_at->format('d/m/Y') }}</p>
                            @endif
                        </div>
                        <span @class([
                            'rounded-full px-3 py-1 text-sm font-medium',
                            'bg-green-100 text-green-900' => $baja->estado === App\Enums\EstadoSunat::Aceptado,
                            'bg-amber-100 text-amber-900' => $baja->estado === App\Enums\EstadoSunat::Pendiente,
                            'bg-red-100 text-red-900' => $conProblema,
                        ])>{{ $baja->estado->etiqueta() }}</span>
                        @if ($baja->resumen?->con_constancia)
                            <button type="button" wire:click="constanciaBaja({{ $baja->id }})" class="min-h-11 px-2 text-amber-800 underline">Constancia</button>
                        @endif
                        @if ($baja->estado === App\Enums\EstadoSunat::Revisar)
                            <x-boton type="button" tipo="secundario" wire:click="reintentarBaja({{ $baja->id }})" wire:loading.attr="disabled">Enviar ahora</x-boton>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</main>
