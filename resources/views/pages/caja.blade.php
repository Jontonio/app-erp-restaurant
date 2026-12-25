<?php

use App\Enums\DocumentoIdentidad;
use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Enums\TipoDocumento;
use App\Enums\TipoMovimientoCaja;
use App\Exceptions\CajaRechazada;
use App\Exceptions\FacturacionRechazada;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Caja;
use App\Models\Comprobante;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\TurnoCaja;
use App\Models\Venta;
use App\Services\Acceso\AutorizacionPorPin;
use App\Services\Caja\AnularVenta;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\PartesIguales;
use App\Services\Caja\ResumenTurno;
use App\Services\Caja\TurnosCaja;
use App\Services\Facturacion\AvisosSunat;
use App\Services\Facturacion\ConfigurarFacturacion;
use App\Services\Facturacion\ConvertirVenta;
use App\Services\Impresion\ColaImpresion;
use App\Services\Impresion\EstadoImpresion;
use App\Support\EmpresaActual;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Caja: turno del cajero, cuentas por cobrar, cobro dividido y arqueo. Los importes
 * se calculan en el servidor; la pantalla solo propone.
 */
new #[Title('Caja')] class extends Component
{
    use EligeLocal;

    public int|string $cajaId = '';

    public string $montoInicial = '';

    public string $nuevaCaja = '';

    #[Locked]
    public ?int $pedidoId = null;

    #[Locked]
    public string $clave = '';

    /** total, platos, personas o monto. */
    public string $modo = 'total';

    /** @var array<int, int|string> Cantidad a cobrar por ítem */
    public array $platos = [];

    public int|string $personas = 2;

    public string $monto = '';

    public string $descuento = '';

    public string $descuentoMotivo = '';

    /** @var list<array{medio: string, monto: string, recibido: string, referencia: string}> */
    public array $pagos = [];

    public ?int $autorizaId = null;

    public string $pin = '';

    public string $clienteNombre = '';

    public string $clienteDocumento = '';

    public string $clienteDireccion = '';

    /** Boleta, factura o nota de venta (App\Enums\TipoDocumento). */
    public string $documento = 'nota_venta';

    /** Documento de quien pide boleta (App\Enums\DocumentoIdentidad). */
    public string $clienteTipo = '0';

    /** El nombre y la dirección se llenaron solos, de un comprobante anterior. */
    #[Locked]
    public bool $clienteRecordado = false;

    /** Venta ya cobrada a la que se le dará boleta o factura. */
    #[Locked]
    public ?int $convertirId = null;

    /** Número de venta o de comprobante, para encontrar una que ya no está entre las últimas. */
    public string $buscarVenta = '';

    #[Locked]
    public ?int $ultimaVentaId = null;

    public string $tipoMovimiento = 'gasto';

    public string $montoMovimiento = '';

    public string $motivoMovimiento = '';

    public bool $cerrando = false;

    /** @var array<string, int|string> Cantidad por denominación, con clave en céntimos ("c5000"): un punto en la clave confunde la validación. */
    public array $arqueo = [];

    public string $observacion = '';

    #[Locked]
    public ?int $turnoCerradoId = null;

    /** Turno de otro cajero que un administrador está cerrando. */
    #[Locked]
    public ?int $turnoAjenoId = null;

    #[Locked]
    public ?int $anularId = null;

    public string $motivoAnulacion = '';

    public function mount(): void
    {
        // Enlace desde el cierre del día. Si el turno ya se cerró o es propio, abre la caja normal.
        $turnoId = request()->integer('turno');

        if (Gate::allows(Permiso::GestionarCajas->value) && $this->turnosDeOtros()->whereKey($turnoId)->exists()) {
            $this->empezarCierreAjeno($turnoId);
        }
    }

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $empresa = app(EmpresaActual::class);
        $local = $this->localElegido()->id;

        return [
            "echo-private:{$empresa->canal("local.{$local}.caja")},PedidoActualizado" => '$refresh',
            "echo-private:{$empresa->canal("local.{$local}.mesas")},MesasActualizadas" => '$refresh',
        ];
    }

    public function updatedLocalId(): void
    {
        $this->cerrarCobro();
        $this->reset('cajaId', 'turnoCerradoId', 'ultimaVentaId');
    }

    public function crearCaja(GestionCajas $cajas): void
    {
        Gate::authorize(Permiso::GestionarCajas->value);
        $datos = $this->validate(['nuevaCaja' => ['required', 'string', 'min:2', 'max:40']]);

        try {
            $cajas->crear($this->localElegido(), $datos['nuevaCaja']);
            $this->reset('nuevaCaja');
        } catch (CajaRechazada $e) {
            $this->addError('nuevaCaja', $e->getMessage());
        }
    }

    public function abrirTurno(TurnosCaja $turnos): void
    {
        Gate::authorize(Permiso::OperarCaja->value);
        $datos = $this->validate([
            'cajaId' => ['required', 'integer'],
            'montoInicial' => ['required', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
        ], ['montoInicial.regex' => 'Escribe el monto en soles, con hasta dos decimales.']);

        $caja = Caja::where('local_id', $this->localElegido()->id)->findOrFail($datos['cajaId']);

        try {
            $turnos->abrir($caja, auth()->user(), $datos['montoInicial']);
            $this->reset('montoInicial', 'turnoCerradoId');
        } catch (CajaRechazada $e) {
            $this->addError('cajaId', $e->getMessage());
        }
    }

    public function registrarMovimiento(TurnosCaja $turnos): void
    {
        $turno = $this->turno() ?? abort(409);
        $datos = $this->validate([
            'tipoMovimiento' => ['required', Rule::enum(TipoMovimientoCaja::class)],
            'montoMovimiento' => ['required', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'motivoMovimiento' => ['required', 'string', 'min:3', 'max:200'],
        ], ['montoMovimiento.regex' => 'Escribe el monto en soles, con hasta dos decimales.']);

        try {
            $turnos->registrarMovimiento($turno, TipoMovimientoCaja::from($datos['tipoMovimiento']), $datos['montoMovimiento'], $datos['motivoMovimiento'], auth()->user());
            $this->reset('montoMovimiento', 'motivoMovimiento');
        } catch (CajaRechazada $e) {
            $this->addError('montoMovimiento', $e->getMessage());
        }
    }

    public function empezarCierre(): void
    {
        $this->cerrarCobro();
        $this->cerrando = true;
        $this->vaciarArqueo();
    }

    /**
     * Un cajero se fue sin cerrar: un administrador cuenta su caja y cierra por él.
     */
    public function empezarCierreAjeno(int $id): void
    {
        Gate::authorize(Permiso::GestionarCajas->value);
        $turno = $this->turnosDeOtros()->findOrFail($id);

        $this->cerrarCobro();
        $this->turnoAjenoId = $turno->id;
        $this->vaciarArqueo();
    }

    public function cancelarCierre(): void
    {
        $this->resetErrorBag();
        $this->reset('cerrando', 'turnoAjenoId', 'arqueo', 'observacion');
    }

    private function vaciarArqueo(): void
    {
        $this->reset('observacion', 'turnoCerradoId');
        $this->arqueo = array_fill_keys(array_map(fn (string $denominacion): string => 'c'.bcmul($denominacion, '100', 0), TurnosCaja::DENOMINACIONES), '');
    }

    public function cerrarTurno(TurnosCaja $turnos): void
    {
        $turno = ($this->turnoAjenoId === null ? $this->turno() : $this->turnosDeOtros()->find($this->turnoAjenoId)) ?? abort(409);
        $datos = $this->validate([
            'arqueo' => ['array'],
            'arqueo.*' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'observacion' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $arqueo = [];

            foreach (TurnosCaja::DENOMINACIONES as $denominacion) {
                $arqueo[$denominacion] = $datos['arqueo']['c'.bcmul($denominacion, '100', 0)] ?? 0;
            }

            $turnos->cerrar($turno, $arqueo, auth()->user(), $datos['observacion'] ?: null);
            $this->turnoCerradoId = $turno->id;
            $this->reset('cerrando', 'turnoAjenoId', 'arqueo', 'observacion', 'ultimaVentaId');
        } catch (CajaRechazada $e) {
            $this->addError('arqueo', $e->getMessage());
        }
    }

    public function elegir(int $id): void
    {
        $pedido = $this->porCobrar()->findOrFail($id);

        $this->cerrarCobro();
        $this->ultimaVentaId = null;
        $this->pedidoId = $pedido->id;
        $this->clave = (string) Str::uuid();
        $this->modo = 'total';
        $this->pagos = [$this->lineaDePago()];
        $this->documento = ($this->emite() ? TipoDocumento::Boleta : TipoDocumento::NotaVenta)->value;
    }

    public function cerrarCobro(): void
    {
        $this->resetErrorBag();
        $this->reset('pedidoId', 'clave', 'modo', 'platos', 'personas', 'monto', 'descuento', 'descuentoMotivo', 'pagos', 'autorizaId', 'pin', 'clienteNombre', 'clienteDocumento', 'clienteDireccion', 'documento', 'clienteTipo', 'clienteRecordado', 'convertirId', 'cerrando', 'turnoAjenoId', 'anularId', 'motivoAnulacion');
    }

    public function empezarAnulacion(int $ventaId): void
    {
        $turno = $this->turno() ?? abort(409);
        $venta = Venta::vigentes()->where('turno_id', $turno->id)->findOrFail($ventaId);

        $this->cerrarCobro();
        $this->ultimaVentaId = null;
        $this->anularId = $venta->id;
    }

    public function anularVenta(AnularVenta $anular, AutorizacionPorPin $autorizacion): void
    {
        $turno = $this->turno() ?? abort(409);
        $venta = Venta::where('turno_id', $turno->id)->findOrFail($this->anularId);
        $conPin = ! Gate::allows(Permiso::GestionarCajas->value);
        $datos = $this->validate([
            'motivoAnulacion' => ['required', 'string', 'min:3', 'max:200'],
            'autorizaId' => [Rule::requiredIf($conPin), 'nullable', 'integer'],
            'pin' => [Rule::requiredIf($conPin), 'nullable', 'string', 'max:12'],
        ]);
        $autoriza = $conPin ? $autorizacion->verificar($this->localElegido(), (int) $datos['autorizaId'], $datos['pin']) : auth()->user();

        try {
            $anular->handle($venta, $datos['motivoAnulacion'], auth()->user(), $autoriza);
            $this->cerrarCobro();
        } catch (CajaRechazada $e) {
            $this->reset('pin');
            $this->addError('motivoAnulacion', $e->getMessage());
        }
    }

    public function empezarConversion(int $ventaId): void
    {
        $turno = $this->turno() ?? abort(409);
        abort_unless($this->emite(), 409, 'Falta configurar la facturación.');
        $venta = Venta::vigentes()->where('turno_id', $turno->id)->where('total', '>', 0)->doesntHave('comprobante')->findOrFail($ventaId);

        $this->cerrarCobro();
        $this->ultimaVentaId = null;
        $this->convertirId = $venta->id;
        $this->documento = TipoDocumento::Boleta->value;
    }

    /**
     * Da boleta o factura por una venta ya cobrada, sin tocar sus pagos.
     */
    public function convertir(ConvertirVenta $convertir): void
    {
        $turno = $this->turno() ?? abort(409);
        $venta = Venta::where('turno_id', $turno->id)->findOrFail($this->convertirId);
        $datos = $this->validate($this->reglasDelDocumento());

        try {
            $convertir->handle($venta, TipoDocumento::from($datos['documento']), $this->cliente(), auth()->user());
        } catch (FacturacionRechazada $e) {
            $this->addError('documento', $e->getMessage());

            return;
        }

        $this->cerrarCobro();
        $this->ultimaVentaId = $venta->id;
    }

    public function updatedDocumento(): void
    {
        $this->resetErrorBag();
        $this->recordarCliente();
    }

    public function updatedClienteTipo(): void
    {
        $this->resetErrorBag();
        $this->recordarCliente();
    }

    public function updatedClienteDocumento(): void
    {
        $this->recordarCliente();
    }

    /**
     * Otra copia en la ticketera, marcada como reimpresión.
     */
    public function reimprimir(int $ventaId, ColaImpresion $cola): void
    {
        $turno = $this->turno() ?? abort(409);
        $trabajo = $cola->copiaDeVenta(Venta::where('turno_id', $turno->id)->findOrFail($ventaId), auth()->user());
        abort_if($trabajo === null, 409, 'Este local no tiene ticketera para los cobros.');
        session()->flash('aviso', "Se mandó a imprimir: {$trabajo->titulo}.");
    }

    public function updatedModo(string $modo): void
    {
        $this->resetErrorBag();

        if ($modo === 'platos') {
            $this->platos = [];
        }
    }

    public function agregarPago(): void
    {
        if (count($this->pagos) < 4) {
            $this->pagos[] = $this->lineaDePago(MedioPago::Tarjeta);
        }
    }

    public function quitarPago(int $indice): void
    {
        unset($this->pagos[$indice]);
        $this->pagos = array_values($this->pagos) ?: [$this->lineaDePago()];
    }

    public function cobrar(CobrarCuenta $cobrar, AutorizacionPorPin $autorizacion): void
    {
        $turno = $this->turno() ?? abort(409, 'Abre tu turno para cobrar.');
        $pedido = $this->porCobrar()->findOrFail($this->pedidoId);

        $datos = $this->validate([
            'modo' => ['required', Rule::in(['total', 'platos', 'personas', 'monto'])],
            'platos' => ['array'],
            'platos.*' => ['nullable', 'integer', 'min:0', 'max:999'],
            'personas' => ['required_if:modo,personas', 'nullable', 'integer', 'min:1', 'max:30'],
            'monto' => ['required_if:modo,monto', 'nullable', 'string', 'max:12'],
            'descuento' => ['nullable', 'string', 'max:12'],
            'descuentoMotivo' => ['nullable', 'string', 'max:200'],
            'pagos' => ['required', 'array', 'min:1', 'max:4'],
            'pagos.*.medio' => ['required', Rule::enum(MedioPago::class)],
            'pagos.*.monto' => ['nullable', 'string', 'max:12'],
            'pagos.*.recibido' => ['nullable', 'string', 'max:12'],
            'pagos.*.referencia' => ['nullable', 'string', 'max:40'],
            ...$this->reglasDelDocumento(),
            'autorizaId' => ['nullable', 'integer'],
            'pin' => ['nullable', 'string', 'max:12'],
        ]);

        $cobro = $this->cobro($pedido, $cobrar);
        $autoriza = filled($datos['autorizaId']) && filled($datos['pin'])
            ? $autorizacion->verificar($this->localElegido(), (int) $datos['autorizaId'], $datos['pin'])
            : null;

        try {
            $venta = $cobrar->handle($pedido, $turno, auth()->user(), [
                'clave' => $this->clave,
                ...$cobro['datos'],
                'descuento' => $datos['descuento'] ?: null,
                'descuento_motivo' => $datos['descuentoMotivo'] ?: null,
                'pagos' => $this->completarPagos($datos['pagos'], $cobro['subtotal']),
                'cliente_nombre' => $datos['clienteNombre'] ? mb_substr($datos['clienteNombre'], 0, 100) : null,
                'cliente_documento' => $this->cliente()['numero'] ?: null,
                'comprobante' => $datos['documento'] === TipoDocumento::NotaVenta->value
                    ? null
                    : ['tipo' => TipoDocumento::from($datos['documento']), 'cliente' => $this->cliente()],
            ], $autoriza);
        } catch (FacturacionRechazada $e) {
            $this->addError('documento', $e->getMessage());

            return;
        } catch (CajaRechazada $e) {
            $this->addError('pagos', $e->getMessage());

            return;
        }

        $personas = $this->modo === 'personas' ? max(1, (int) $this->personas - 1) : 2;
        $pedido->refresh();
        $this->cerrarCobro();
        $this->ultimaVentaId = $venta->id;

        if ($pedido->estado->estaEnCurso()) {
            $this->elegir($pedido->id);
            $this->ultimaVentaId = $venta->id;
            $this->modo = $pedido->division?->value === 'platos' ? 'platos' : ($personas > 1 ? 'personas' : 'total');
            $this->personas = $personas;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $local = $this->localElegido();
        $turno = $this->turno();
        $pedido = $this->pedidoId === null ? null : $this->porCobrar()->with('mesas')->find($this->pedidoId);
        $cobro = $pedido === null ? null : $this->cobro($pedido, app(CobrarCuenta::class));
        $limite = (string) $local->empresa->descuento_maximo_cajero;
        $necesitaPin = $cobro !== null
            && filled($this->descuento)
            && is_numeric($this->descuento)
            && bccomp(bcmul((string) $this->descuento, '100', 4), bcmul($cobro['subtotal'], $limite, 4), 4) > 0
            && ! Gate::allows(Permiso::GestionarCajas->value);
        $puedeGestionar = Gate::allows(Permiso::GestionarCajas->value);
        $porAnular = $this->anularId === null || $turno === null ? null : Venta::where('turno_id', $turno->id)->with('pagos')->find($this->anularId);

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'turno' => $turno,
            'resumen' => $turno === null ? null : app(ResumenTurno::class)->de($turno),
            'cajas' => Caja::where('local_id', $local->id)->where('activo', true)->with('turnoAbierto.user')->orderBy('nombre')->get(),
            'cuentas' => $turno === null ? new Collection : $this->porCobrar()->with('mesas')->orderByRaw('cuenta_pedida_at is null')->orderBy('cuenta_pedida_at')->orderBy('id')->get(),
            'pedido' => $pedido,
            'cobro' => $cobro,
            'limite' => $limite,
            'necesitaPin' => $necesitaPin,
            'autorizadores' => $necesitaPin || ($porAnular !== null && ! $puedeGestionar) ? app(AutorizacionPorPin::class)->autorizadores($local) : [],
            'ventas' => $turno === null ? new Collection : $this->ventasDelTurno($turno),
            'emite' => $turno !== null && $this->emite(),
            'porConvertir' => $this->convertirId === null || $turno === null ? null : Venta::where('turno_id', $turno->id)->find($this->convertirId),
            'ultimaVenta' => $this->ultimaVentaId === null ? null : Venta::with('pagos', 'comprobante', 'empresa')->find($this->ultimaVentaId),
            'turnoCerrado' => $this->turnoCerradoId === null ? null : TurnoCaja::with('user')->find($this->turnoCerradoId),
            'puedeGestionar' => $puedeGestionar,
            'impresion' => app(EstadoImpresion::class)->de($local),
            'avisosSunat' => app(AvisosSunat::class)->del($local),
            'porAnular' => $porAnular,
            'turnosDeOtros' => $puedeGestionar ? $this->turnosDeOtros()->get() : new Collection,
            'turnoAjeno' => $this->turnoAjenoId === null ? null : $this->turnosDeOtros()->find($this->turnoAjenoId),
        ];
    }

    private function turno(): ?TurnoCaja
    {
        return TurnoCaja::where('local_id', $this->localElegido()->id)
            ->where('user_id', auth()->id())
            ->whereNull('cerrado_at')
            ->with('caja')
            ->first();
    }

    private function emite(): bool
    {
        $turno = $this->turno();

        return $turno !== null && app(ConfigurarFacturacion::class)->listaPara($turno->caja);
    }

    /**
     * Las últimas del turno, o las que coinciden con el número buscado.
     *
     * @return Collection<int, Venta>
     */
    private function ventasDelTurno(TurnoCaja $turno): Collection
    {
        // De "B001-25" o "NV01-000025" interesa lo que va después del guion.
        $numero = (int) Str::afterLast(trim($this->buscarVenta), '-');

        return Venta::where('turno_id', $turno->id)
            ->when($numero > 0, fn ($ventas) => $ventas->where(fn ($query) => $query
                ->where('numero', $numero)
                ->orWhereHas('comprobante', fn ($comprobante) => $comprobante->where('numero', $numero))))
            ->with(['pedido.mesas', 'pedido.mesa', 'comprobante' => fn ($comprobante) => $comprobante->select('id', 'empresa_id', 'venta_id', 'tipo_documento', 'serie', 'numero', 'emitido_at')])
            ->latest('id')
            ->limit(10)
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasDelDocumento(): array
    {
        return [
            'documento' => ['required', Rule::in([TipoDocumento::NotaVenta->value, TipoDocumento::Boleta->value, TipoDocumento::Factura->value])],
            'clienteTipo' => ['required', Rule::enum(DocumentoIdentidad::class)],
            'clienteDocumento' => ['nullable', 'string', 'max:15'],
            'clienteNombre' => ['nullable', 'string', 'max:200'],
            'clienteDireccion' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * Datos de quien compra, sin lo que quedó escrito en campos que ya no se ven.
     *
     * @return array{tipo: DocumentoIdentidad, numero: string, nombre: string, direccion: string}
     */
    private function cliente(): array
    {
        $esFactura = $this->documento === TipoDocumento::Factura->value;
        $esNota = $this->documento === TipoDocumento::NotaVenta->value;
        $tipo = $esFactura ? DocumentoIdentidad::Ruc : (DocumentoIdentidad::tryFrom($this->clienteTipo) ?? DocumentoIdentidad::Ninguno);

        return [
            'tipo' => $tipo,
            'numero' => $tipo === DocumentoIdentidad::Ninguno && ! $esNota ? '' : mb_strtoupper(trim($this->clienteDocumento)),
            'nombre' => trim($this->clienteNombre),
            'direccion' => $esFactura ? trim($this->clienteDireccion) : '',
        ];
    }

    /**
     * Llena el nombre con el del último comprobante de ese documento. Si el número cambia
     * a uno desconocido, quita lo que llenó: no debe quedar el nombre de otro cliente.
     */
    private function recordarCliente(): void
    {
        $cliente = $this->cliente();
        $anterior = $cliente['numero'] !== '' && $cliente['tipo'] !== DocumentoIdentidad::Ninguno && $cliente['tipo']->acepta($cliente['numero'])
            ? Comprobante::where('cliente_numero', $cliente['numero'])->where('cliente_tipo', $cliente['tipo'])->latest('id')->first(['id', 'cliente_nombre', 'cliente_direccion'])
            : null;

        if ($anterior !== null) {
            $this->clienteNombre = $anterior->cliente_nombre;
            $this->clienteDireccion = (string) $anterior->cliente_direccion;
            $this->clienteRecordado = true;
        } elseif ($this->clienteRecordado) {
            $this->reset('clienteNombre', 'clienteDireccion', 'clienteRecordado');
        }
    }

    /**
     * Turnos abiertos del local que no son de quien mira.
     *
     * @return \Illuminate\Database\Eloquent\Builder<TurnoCaja>
     */
    private function turnosDeOtros(): \Illuminate\Database\Eloquent\Builder
    {
        return TurnoCaja::where('local_id', $this->localElegido()->id)
            ->where('user_id', '!=', auth()->id())
            ->whereNull('cerrado_at')
            ->with('user', 'caja')
            ->orderBy('id');
    }

    /**
     * Cuentas del local con algo por cobrar.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Pedido>
     */
    private function porCobrar(): \Illuminate\Database\Eloquent\Builder
    {
        return Pedido::where('local_id', $this->localElegido()->id)
            ->whereIn('estado', [EstadoPedido::Abierto, EstadoPedido::PorCobrar])
            ->whereColumn('total', '>', 'cobrado');
    }

    /**
     * Qué se cobra ahora según el modo elegido, y cuánto suma antes del descuento.
     *
     * @return array{subtotal: string, datos: array<string, mixed>, items: Collection<int, PedidoItem>, quedan: array<int, int>, partes: list<string>}
     */
    private function cobro(Pedido $pedido, CobrarCuenta $cobrar): array
    {
        $quedan = $cobrar->platosPorCobrar($pedido);
        $items = PedidoItem::whereKey(array_keys($quedan))->where('estado', '!=', EstadoItem::Anulado)->with('opciones')->orderBy('id')->get();
        $pendiente = $pedido->pendiente();
        $porPlatos = $pedido->division?->value === 'platos';
        $porMontos = $pedido->division?->value === 'monto';
        $partes = PartesIguales::de($pendiente, max(1, (int) $this->personas));

        [$subtotal, $datos] = match (true) {
            $this->modo === 'platos' && ! $porMontos => $this->porPlatos($items, $quedan),
            $this->modo === 'personas' && ! $porPlatos && count($partes) > 1 => [$partes[0], ['modo' => 'monto', 'monto' => $partes[0]]],
            $this->modo === 'monto' && ! $porPlatos && preg_match('/^\d{1,8}(\.\d{1,2})?$/', $this->monto) === 1 => [bcadd($this->monto, '0', 2), ['modo' => 'monto', 'monto' => $this->monto]],
            $this->modo === 'monto' && ! $porPlatos => ['0.00', ['modo' => 'monto', 'monto' => $this->monto]],
            default => [$pendiente, ['modo' => 'total']],
        };

        return ['subtotal' => $subtotal, 'datos' => $datos, 'items' => $items, 'quedan' => $quedan, 'partes' => $partes];
    }

    /**
     * @param  Collection<int, PedidoItem>  $items
     * @param  array<int, int>  $quedan
     * @return array{string, array<string, mixed>}
     */
    private function porPlatos(Collection $items, array $quedan): array
    {
        $elegidos = [];
        $subtotal = '0.00';

        foreach ($items as $item) {
            $cantidad = min((int) ($this->platos[$item->id] ?? 0), $quedan[$item->id] ?? 0);

            if ($cantidad > 0) {
                $elegidos[$item->id] = $cantidad;
                $subtotal = bcadd($subtotal, bcmul((string) $item->precio, (string) $cantidad, 2), 2);
            }
        }

        return [$subtotal, ['modo' => 'platos', 'platos' => $elegidos]];
    }

    /**
     * Una sola línea puede ir sin monto: cubre lo que falta del total.
     *
     * @param  list<array{medio: string, monto?: ?string, recibido?: ?string, referencia?: ?string}>  $pagos
     * @return list<array{medio: string, monto: string, recibido: ?string, referencia: ?string}>
     */
    private function completarPagos(array $pagos, string $subtotal): array
    {
        $total = bcsub($subtotal, is_numeric($this->descuento) ? bcadd((string) $this->descuento, '0', 2) : '0', 2);
        $conMonto = array_filter($pagos, fn (array $pago): bool => filled($pago['monto'] ?? null));
        $suma = array_reduce($conMonto, fn (string $suma, array $pago): string => is_numeric($pago['monto']) ? bcadd($suma, (string) $pago['monto'], 2) : $suma, '0.00');
        // Un descuento total no lleva pagos.
        if ($conMonto === [] && bccomp($total, '0', 2) === 0) {
            return [];
        }

        $faltan = count($pagos) - count($conMonto);

        return array_values(array_map(fn (array $pago): array => [
            'medio' => $pago['medio'],
            'monto' => filled($pago['monto'] ?? null) ? (string) $pago['monto'] : ($faltan === 1 ? bcsub($total, $suma, 2) : '0'),
            'recibido' => filled($pago['recibido'] ?? null) ? (string) $pago['recibido'] : null,
            'referencia' => filled($pago['referencia'] ?? null) ? (string) $pago['referencia'] : null,
        ], $pagos));
    }

    /**
     * @return array{medio: string, monto: string, recibido: string, referencia: string}
     */
    private function lineaDePago(MedioPago $medio = MedioPago::Efectivo): array
    {
        return ['medio' => $medio->value, 'monto' => '', 'recibido' => '', 'referencia' => ''];
    }
};
?>

@php($soles = fn ($monto) => 'S/ '.number_format((float) $monto, 2))

<main wire:poll.30s class="mx-auto flex max-w-6xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Caja · {{ $local->nombre }}</h1>
            @if ($turno)
                <p class="text-stone-600">{{ $turno->caja->nombre }} · turno desde las {{ $turno->abierto_at->format('H:i') }} · inicial {{ $soles($turno->monto_inicial) }}</p>
            @else
                <p class="text-stone-600">Abre tu turno con el efectivo que hay en la caja.</p>
            @endif
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <x-aviso />

    @if ($impresion['problema'])
        <p class="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-red-900" role="alert">
            {{ $impresion['problema'] }} <a href="{{ route('impresion', ['local' => $local->id]) }}" class="underline">Ver la cola</a>
        </p>
    @endif

    <x-avisos-sunat :avisos="$avisosSunat" :local="$local" />

    @if ($turnoCerrado)
        <section class="flex flex-col gap-1 rounded-xl border border-stone-200 bg-white p-5" role="status">
            <h2 class="text-lg font-semibold">Turno cerrado{{ $turnoCerrado->user_id === auth()->id() ? '' : " · {$turnoCerrado->user->name}" }}</h2>
            <p>Esperado {{ $soles($turnoCerrado->efectivo_esperado) }} · contado {{ $soles($turnoCerrado->efectivo_contado) }}</p>
            <p @class(['font-semibold', 'text-green-800' => (float) $turnoCerrado->diferencia === 0.0, 'text-red-700' => (float) $turnoCerrado->diferencia !== 0.0])>
                {{ (float) $turnoCerrado->diferencia === 0.0 ? 'La caja cuadra.' : ((float) $turnoCerrado->diferencia > 0 ? 'Sobran ' : 'Faltan ').$soles(abs((float) $turnoCerrado->diferencia)) }}
            </p>
        </section>
    @endif

    @if ($turnoAjeno)
        <div class="max-w-md">
            <x-arqueo :turno="$turnoAjeno" />
        </div>
    @elseif ($turnosDeOtros->isNotEmpty())
        <section class="rounded-xl border border-stone-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Turnos abiertos de otros cajeros</h2>
            <ul class="flex flex-col divide-y divide-stone-200 text-sm">
                @foreach ($turnosDeOtros as $otro)
                    <li wire:key="otro-{{ $otro->id }}" class="flex items-center justify-between gap-3 py-2">
                        <span>{{ $otro->caja->nombre }} · {{ $otro->user->name }} · desde {{ $otro->abierto_at->format('d/m H:i') }}</span>
                        <button type="button" wire:click="empezarCierreAjeno({{ $otro->id }})" class="min-h-11 px-2 text-amber-800 underline">Contar y cerrar</button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if (! $turno)
        <div class="grid gap-4 md:grid-cols-2 md:items-start">
            <form wire:submit="abrirTurno" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                <h2 class="text-lg font-semibold">Abrir turno</h2>
                @if ($cajas->isEmpty())
                    <p class="text-stone-600">Este local no tiene cajas.{{ $puedeGestionar ? ' Crea una a la derecha.' : ' Pide a un administrador que cree una.' }}</p>
                @else
                    <x-campo nombre="cajaId" etiqueta="Caja">
                        <select id="cajaId" wire:model="cajaId" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                            <option value="">Elige la caja…</option>
                            @foreach ($cajas as $caja)
                                <option value="{{ $caja->id }}" @disabled($caja->turnoAbierto)>{{ $caja->nombre }}{{ $caja->turnoAbierto ? " · en uso por {$caja->turnoAbierto->user->name}" : '' }}</option>
                            @endforeach
                        </select>
                    </x-campo>
                    <x-campo nombre="montoInicial" etiqueta="Efectivo inicial (S/)" inputmode="decimal" placeholder="150.00" />
                    <x-boton wire:loading.attr="disabled">Abrir turno</x-boton>
                @endif
            </form>

            @if ($puedeGestionar)
                <form wire:submit="crearCaja" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                    <h2 class="text-lg font-semibold">Nueva caja</h2>
                    <p class="text-sm text-stone-600">Cada caja numera sus notas de venta con su propia serie.</p>
                    <x-campo nombre="nuevaCaja" etiqueta="Nombre" placeholder="Caja 2" />
                    <x-boton tipo="secundario" wire:loading.attr="disabled">Crear caja</x-boton>
                </form>
            @endif
        </div>
    @else
        <div class="grid gap-4 lg:grid-cols-[1fr_26rem] lg:items-start">
            <section class="flex flex-col gap-4">
                <div class="overflow-x-auto rounded-xl border border-stone-200 bg-white">
                    <table class="w-full text-left">
                        <thead class="border-b border-stone-200 text-sm text-stone-600">
                            <tr>
                                <th class="px-4 py-3 font-medium">Cuenta</th>
                                <th class="px-4 py-3 font-medium">Total</th>
                                <th class="px-4 py-3 font-medium">Falta</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-200">
                            @forelse ($cuentas as $cuenta)
                                <tr wire:key="cuenta-{{ $cuenta->id }}" wire:click="elegir({{ $cuenta->id }})" @class(['cursor-pointer hover:bg-stone-50', 'bg-amber-50' => $cuenta->id === $pedidoId])>
                                    <td class="px-4 py-3">
                                        <span class="block font-medium">{{ $cuenta->destino() }}</span>
                                        <span class="block text-sm text-stone-600">Pedido {{ $cuenta->numero }}{{ $cuenta->estado === App\Enums\EstadoPedido::PorCobrar ? ' · pidió la cuenta' : '' }}</span>
                                    </td>
                                    <td class="px-4 py-3">{{ $soles($cuenta->total) }}</td>
                                    <td class="px-4 py-3 font-semibold">{{ $soles($cuenta->pendiente()) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="px-4 py-3 text-stone-600">No hay cuentas por cobrar.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="grid gap-4 md:grid-cols-2 md:items-start">
                    <section class="rounded-xl border border-stone-200 bg-white p-5">
                        <h2 class="mb-2 text-lg font-semibold">Ventas del turno</h2>
                        <input type="search" wire:model.live.debounce.400ms="buscarVenta" aria-label="Buscar por número" placeholder="Buscar por número" inputmode="search" class="mb-1 min-h-11 w-full rounded-lg border border-stone-300 px-3 text-sm">
                        <ul class="flex flex-col divide-y divide-stone-200 text-sm">
                            @forelse ($ventas as $venta)
                                <li wire:key="venta-{{ $venta->id }}" class="flex flex-wrap justify-between gap-x-3 py-2">
                                    <span>
                                        <span class="block font-medium">{{ ($venta->comprobante ?? $venta)->codigo() }}</span>
                                        <span class="block text-stone-600">{{ $venta->created_at->format('H:i') }} · {{ $venta->pedido->destino() }}{{ $venta->comprobante ? " · {$venta->codigo()}" : '' }}</span>
                                    </span>
                                    <span @class(['shrink-0 font-medium', 'text-stone-500 line-through' => $venta->estaAnulada()])>{{ $soles($venta->total) }}</span>
                                    <span class="flex w-full flex-wrap justify-end gap-x-3">
                                        @if ($venta->estaAnulada())
                                            <span class="text-red-700">Anulada</span>
                                        @elseif ($venta->comprobante)
                                            <a href="{{ $venta->comprobante->enlace() }}" target="_blank" class="text-amber-800 underline">PDF</a>
                                        @else
                                            @if ($emite && (float) $venta->total > 0)
                                                <button type="button" wire:click="empezarConversion({{ $venta->id }})" class="text-amber-800 underline">Dar boleta o factura</button>
                                            @endif
                                            <button type="button" wire:click="empezarAnulacion({{ $venta->id }})" class="text-red-700 underline">Anular</button>
                                        @endif
                                        @if ($impresion['notas_venta'])
                                            <button type="button" wire:click="reimprimir({{ $venta->id }})" class="text-amber-800 underline">Reimprimir</button>
                                        @endif
                                        <a href="{{ route('venta.ticket', $venta) }}" target="_blank" class="text-amber-800 underline">Ticket</a>
                                    </span>
                                </li>
                            @empty
                                <li class="py-2 text-stone-600">{{ $buscarVenta === '' ? 'Todavía no hay ventas.' : 'Ninguna venta del turno tiene ese número.' }}</li>
                            @endforelse
                        </ul>
                    </section>

                    <form wire:submit="registrarMovimiento" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                        <h2 class="text-lg font-semibold">Gasto o retiro</h2>
                        <x-campo nombre="tipoMovimiento" etiqueta="Tipo">
                            <select id="tipoMovimiento" wire:model="tipoMovimiento" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                                @foreach (App\Enums\TipoMovimientoCaja::cases() as $opcion)
                                    <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                                @endforeach
                            </select>
                        </x-campo>
                        <x-campo nombre="montoMovimiento" etiqueta="Monto (S/)" inputmode="decimal" />
                        <x-campo nombre="motivoMovimiento" etiqueta="Motivo" placeholder="Compra de hielo" />
                        <x-boton tipo="secundario" wire:loading.attr="disabled">Registrar</x-boton>
                    </form>
                </div>
            </section>

            <aside class="flex flex-col gap-4">
                @if ($ultimaVenta)
                    <section class="rounded-xl border border-green-300 bg-green-50 p-4" role="status">
                        <p class="font-semibold">{{ ($ultimaVenta->comprobante ?? $ultimaVenta)->codigo() }} {{ $ultimaVenta->comprobante ? 'emitida' : 'cobrada' }}: {{ $soles($ultimaVenta->total) }}</p>
                        @php($vuelto = $ultimaVenta->pagos->sum(fn ($pago) => (float) $pago->vuelto))
                        @if ($vuelto > 0)
                            <p class="text-lg font-semibold">Vuelto: {{ $soles($vuelto) }}</p>
                        @endif
                        @if ($ultimaVenta->comprobante?->prueba)
                            <p class="text-sm">Es un documento de prueba, sin valor tributario.</p>
                        @endif
                        <div class="flex flex-wrap gap-x-4">
                            <a href="{{ route('venta.ticket', ['venta' => $ultimaVenta->id, 'imprimir' => 1]) }}" target="_blank" class="inline-flex min-h-11 items-center text-amber-800 underline">Imprimir ticket</a>
                            @if ($comprobante = $ultimaVenta->comprobante)
                                <a href="{{ $comprobante->enlace() }}" target="_blank" class="inline-flex min-h-11 items-center text-amber-800 underline">Ver PDF</a>
                                <a href="https://wa.me/?text={{ rawurlencode(($ultimaVenta->empresa->nombre_comercial ?: $ultimaVenta->empresa->razon_social).": {$comprobante->tipo_documento->etiqueta()} {$comprobante->codigo()} por {$soles($comprobante->total)}. {$comprobante->enlace()}") }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center text-amber-800 underline">Enviar por WhatsApp</a>
                            @endif
                        </div>
                    </section>
                @endif

                @if ($pedido && $cobro)
                    <form wire:submit="cobrar" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h2 class="text-lg font-semibold">{{ $pedido->destino() }}</h2>
                                <p class="text-sm text-stone-600">Total {{ $soles($pedido->total) }}{{ (float) $pedido->cobrado > 0 ? ' · cobrado '.$soles($pedido->cobrado) : '' }} · falta {{ $soles($pedido->pendiente()) }}</p>
                            </div>
                            <button type="button" wire:click="cerrarCobro" class="min-h-11 px-2 text-sm text-amber-800 underline">Cerrar</button>
                        </div>

                        <fieldset class="grid grid-cols-2 gap-2">
                            <legend class="mb-1 text-sm font-medium">Cobrar</legend>
                            @foreach (['total' => 'Todo lo que falta', 'platos' => 'Por platos', 'personas' => 'Entre personas', 'monto' => 'Un monto'] as $valor => $etiqueta)
                                @php($bloqueado = ($pedido->division?->value === 'monto' && $valor === 'platos') || ($pedido->division?->value === 'platos' && in_array($valor, ['personas', 'monto'], true)))
                                <label @class(['flex min-h-11 items-center gap-2 rounded-lg border px-3 text-sm', 'border-amber-600 bg-amber-50' => $modo === $valor, 'border-stone-300' => $modo !== $valor, 'opacity-50' => $bloqueado])>
                                    <input type="radio" wire:model.live="modo" value="{{ $valor }}" @disabled($bloqueado)> {{ $etiqueta }}
                                </label>
                            @endforeach
                        </fieldset>

                        @if ($modo === 'platos')
                            <ul class="flex flex-col divide-y divide-stone-200 text-sm">
                                @foreach ($cobro['items'] as $item)
                                    <li wire:key="plato-{{ $item->id }}" class="flex items-center justify-between gap-3 py-2">
                                        <span>
                                            <span class="block font-medium">{{ $item->titulo() }}</span>
                                            <span class="block text-stone-600">{{ $soles($item->precio) }} · quedan {{ $cobro['quedan'][$item->id] }}</span>
                                        </span>
                                        <input type="number" aria-label="Cuántos {{ $item->titulo() }}" wire:model.live.debounce.300ms="platos.{{ $item->id }}" min="0" max="{{ $cobro['quedan'][$item->id] }}" inputmode="numeric" placeholder="0" class="min-h-11 w-20 rounded-lg border border-stone-300 px-3">
                                    </li>
                                @endforeach
                            </ul>
                        @elseif ($modo === 'personas')
                            <x-campo nombre="personas" etiqueta="Personas que faltan pagar">
                                <input id="personas" type="number" wire:model.live.debounce.300ms="personas" min="1" max="30" inputmode="numeric" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                            </x-campo>
                            <p class="text-sm text-stone-600">Partes: {{ collect($cobro['partes'])->map($soles)->join(' · ') }}. Ahora se cobra la primera.</p>
                        @elseif ($modo === 'monto')
                            <x-campo nombre="monto" etiqueta="Monto a cobrar (S/)">
                                <input id="monto" wire:model.live.debounce.400ms="monto" inputmode="decimal" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                            </x-campo>
                        @endif

                        <div class="grid grid-cols-[8rem_1fr] gap-3 border-t border-stone-200 pt-3">
                            <x-campo nombre="descuento" etiqueta="Descuento (S/)">
                                <input id="descuento" wire:model.live.debounce.400ms="descuento" inputmode="decimal" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                            </x-campo>
                            <x-campo nombre="descuentoMotivo" etiqueta="Motivo del descuento" />
                        </div>
                        @if ($necesitaPin)
                            <div class="flex flex-col gap-3 rounded-lg bg-amber-50 p-3">
                                <p class="text-sm">Supera el {{ $limite }} %: autoriza un administrador con su PIN.</p>
                                <x-campo nombre="autorizaId" etiqueta="Autoriza">
                                    <select id="autorizaId" wire:model="autorizaId" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                                        <option value="">Elige…</option>
                                        @foreach ($autorizadores as $autorizador)
                                            <option value="{{ $autorizador->id }}">{{ $autorizador->name }}</option>
                                        @endforeach
                                    </select>
                                </x-campo>
                                <x-campo nombre="pin" etiqueta="PIN" type="password" inputmode="numeric" autocomplete="off" />
                            </div>
                        @endif

                        @php($totalCobro = bcsub($cobro['subtotal'], is_numeric($descuento) ? bcadd($descuento, '0', 2) : '0', 2))
                        <p class="flex justify-between border-t border-stone-200 pt-3 text-xl font-semibold"><span>A cobrar</span><span>{{ $soles($totalCobro) }}</span></p>

                        <fieldset class="flex flex-col gap-3">
                            <legend class="mb-1 text-sm font-medium">Pagos</legend>
                            @foreach ($pagos as $indice => $pago)
                                <div wire:key="pago-{{ $indice }}" class="grid grid-cols-2 gap-2 rounded-lg border border-stone-200 p-3">
                                    <select aria-label="Medio de pago" wire:model.live="pagos.{{ $indice }}.medio" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                                        @foreach (App\Enums\MedioPago::cases() as $medio)
                                            <option value="{{ $medio->value }}">{{ $medio->etiqueta() }}</option>
                                        @endforeach
                                    </select>
                                    <input aria-label="Monto de este pago" wire:model="pagos.{{ $indice }}.monto" inputmode="decimal" placeholder="{{ count($pagos) === 1 ? 'El total' : 'Lo que falta' }}" class="min-h-11 rounded-lg border border-stone-300 px-3">
                                    @if ($pago['medio'] === 'efectivo')
                                        <input aria-label="Recibido" wire:model="pagos.{{ $indice }}.recibido" inputmode="decimal" placeholder="Recibido" class="min-h-11 rounded-lg border border-stone-300 px-3">
                                    @else
                                        <input aria-label="Referencia" wire:model="pagos.{{ $indice }}.referencia" placeholder="N.º de operación" class="min-h-11 rounded-lg border border-stone-300 px-3">
                                    @endif
                                    @if (count($pagos) > 1)
                                        <button type="button" wire:click="quitarPago({{ $indice }})" class="min-h-11 text-sm text-red-700 underline">Quitar</button>
                                    @endif
                                </div>
                            @endforeach
                            @if (count($pagos) < 4)
                                <button type="button" wire:click="agregarPago" class="min-h-11 self-start text-sm text-amber-800 underline">Agregar otro medio de pago</button>
                            @endif
                            @error('pagos')
                                <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                            @enderror
                        </fieldset>

                        @if ($emite)
                            <x-datos-comprobante :$documento :$clienteTipo :total="$totalCobro" :opciones="[App\Enums\TipoDocumento::Boleta, App\Enums\TipoDocumento::Factura, App\Enums\TipoDocumento::NotaVenta]" />
                        @else
                            <details class="text-sm">
                                <summary class="min-h-11 cursor-pointer py-2">Nombre del cliente (opcional)</summary>
                                <div class="flex flex-col gap-3">
                                    <x-campo nombre="clienteNombre" etiqueta="Nombre" />
                                    <x-campo nombre="clienteDocumento" etiqueta="DNI o RUC" inputmode="numeric" />
                                </div>
                            </details>
                        @endif

                        <x-boton wire:loading.attr="disabled">Cobrar {{ $soles($totalCobro) }}</x-boton>
                        @if ($documento === App\Enums\TipoDocumento::NotaVenta->value || (float) $totalCobro <= 0)
                            <p class="text-xs text-stone-500">Se emite una nota de venta: es control interno, no un comprobante de pago.</p>
                        @endif
                    </form>
                @elseif ($porConvertir)
                    <form wire:submit="convertir" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                        <h2 class="text-lg font-semibold">Boleta o factura de {{ $porConvertir->codigo() }} · {{ $soles($porConvertir->total) }}</h2>
                        <p class="text-sm text-stone-600">Ya está cobrada: no se vuelve a cobrar ni cambia la caja.</p>
                        <x-datos-comprobante :$documento :$clienteTipo :total="$porConvertir->total" :opciones="[App\Enums\TipoDocumento::Boleta, App\Enums\TipoDocumento::Factura]" />
                        <div class="flex gap-2">
                            <x-boton wire:loading.attr="disabled">Emitir</x-boton>
                            <x-boton tipo="secundario" type="button" wire:click="cerrarCobro">Volver</x-boton>
                        </div>
                    </form>
                @elseif ($porAnular)
                    <form wire:submit="anularVenta" class="flex flex-col gap-3 rounded-xl border border-red-300 bg-white p-5">
                        <h2 class="text-lg font-semibold">Anular {{ $porAnular->codigo() }} · {{ $soles($porAnular->total) }}</h2>
                        <p class="text-sm">Devuelve al cliente: {{ $porAnular->pagos->map(fn ($pago) => $soles($pago->monto).' en '.$pago->medio->etiqueta())->join(' · ') }}.</p>
                        <p class="text-sm text-stone-600">La cuenta vuelve a quedar por cobrar. El stock no cambia.</p>
                        <x-campo nombre="motivoAnulacion" etiqueta="Motivo" placeholder="Se cobró a otra mesa" />
                        @unless ($puedeGestionar)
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
                        <div class="flex gap-2">
                            <x-boton wire:loading.attr="disabled">Anular venta</x-boton>
                            <x-boton tipo="secundario" type="button" wire:click="cerrarCobro">Volver</x-boton>
                        </div>
                    </form>
                @elseif ($cerrando)
                    <x-arqueo :turno="$turno" />
                @else
                    <p class="rounded-xl border border-stone-200 bg-white p-5 text-stone-600">Toca una cuenta para cobrarla.</p>
                @endif

                <section class="flex flex-col gap-2 rounded-xl border border-stone-200 bg-white p-5 text-sm">
                    <h2 class="text-lg font-semibold">Mi turno</h2>
                    <p>{{ $resumen['ventas'] }} ventas · {{ $soles($resumen['vendido']) }}</p>
                    @foreach (App\Enums\MedioPago::cases() as $medio)
                        <p class="flex justify-between"><span>{{ $medio->etiqueta() }}</span><span>{{ $soles($resumen['por_medio'][$medio->value]) }}</span></p>
                    @endforeach
                    <p class="flex justify-between"><span>Gastos y retiros</span><span>{{ $soles(bcadd($resumen['gastos'], $resumen['retiros'], 2)) }}</span></p>
                    @unless ($cerrando)
                        <x-boton tipo="secundario" type="button" wire:click="empezarCierre">Cerrar turno</x-boton>
                    @endunless
                </section>
            </aside>
        </div>
    @endif
</main>
