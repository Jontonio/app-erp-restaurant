<?php

namespace App\Services\Facturacion;

use App\Enums\DocumentoIdentidad;
use App\Enums\TipoDocumento;
use App\Exceptions\FacturacionRechazada;
use App\Jobs\EnviarComprobante;
use App\Models\Auditoria;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\DatosFiscales;
use App\Models\EnvioSunat;
use App\Models\Serie;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaItem;
use Illuminate\Support\Facades\DB;

/**
 * Emite la boleta o factura de una venta: la numera, la firma, la guarda y encola su envío.
 * Repetirlo devuelve el mismo comprobante, sin gastar otro número.
 *
 * Bloquea la venta y después la serie.
 *
 * @phpstan-type DatosCliente array{tipo: DocumentoIdentidad, numero?: ?string, nombre?: ?string, direccion?: ?string}
 */
class EmitirComprobante
{
    private const INTENTOS = 3;

    /** Reglamento de comprobantes de pago: sobre este importe, la boleta identifica a quien compra. */
    public const BOLETA_SIN_IDENTIFICAR = '700';

    public function __construct(
        private TasaVigente $tasas,
        private CalcularImpuesto $calcular,
        private FacturadorElectronico $facturador,
    ) {}

    /**
     * @param  DatosCliente  $cliente
     *
     * @throws FacturacionRechazada
     */
    public function handle(Venta $venta, TipoDocumento $tipo, array $cliente, User $emite): Comprobante
    {
        if (! in_array($tipo, [TipoDocumento::Boleta, TipoDocumento::Factura], true)) {
            throw new FacturacionRechazada('Elige boleta o factura.');
        }

        return DB::transaction(fn (): Comprobante => $this->emitir($venta, $tipo, $cliente, $emite), self::INTENTOS);
    }

    /**
     * @param  DatosCliente  $cliente
     */
    private function emitir(Venta $venta, TipoDocumento $tipo, array $cliente, User $emite): Comprobante
    {
        $venta = Venta::whereKey($venta->id)->lockForUpdate()->firstOrFail();
        // Basta con el bloqueo de la venta: bloquear aquí un hueco vacío cruzaría a dos cajas que emiten a la vez.
        $anterior = $venta->comprobante()->first();

        if ($anterior !== null) {
            return $anterior->tipo_documento === $tipo
                ? $anterior
                : throw new FacturacionRechazada("Esa venta ya tiene la {$anterior->codigo()}.");
        }

        if ($venta->estaAnulada()) {
            throw new FacturacionRechazada("La venta {$venta->codigo()} está anulada.");
        }

        $cliente = $this->cliente($tipo, $cliente, $venta->total);
        $datos = $this->datos();
        $ahora = now();
        $tasa = $this->tasas->para($ahora);
        $lineas = VentaItem::where('venta_id', $venta->id)->orderBy('id')->get();
        $calculo = $this->calcular->handle($lineas->pluck('importe')->all(), $venta->descuento, $tasa->total());

        $serie = Serie::where('caja_id', $venta->caja_id)
            ->where('tipo_documento', $tipo)
            ->where('activo', true)
            ->lockForUpdate()
            ->first() ?? throw new FacturacionRechazada("Esta caja no tiene serie de {$tipo->etiqueta()}.");

        $comprobante = new Comprobante([
            ...$cliente,
            'local_id' => $venta->local_id,
            'venta_id' => $venta->id,
            'serie_id' => $serie->id,
            'user_id' => $emite->id,
            'tipo_documento' => $tipo,
            'serie' => $serie->serie,
            'numero' => $serie->ultimo_numero + 1,
            'emitido_at' => $ahora,
            'regimen' => $tasa->regimen,
            'igv' => $tasa->igv,
            'ipm' => $tasa->ipm,
            'gravado' => $calculo['gravado'],
            'impuesto' => $calculo['impuesto'],
            'descuento' => $venta->descuento,
            'total' => $calculo['total'],
            'prueba' => ! config('facturacion.produccion'),
        ]);
        $comprobante->empresa_id = $venta->empresa_id;
        $items = $lineas->map(fn (VentaItem $linea, int $i): ComprobanteItem => new ComprobanteItem([
            ...$calculo['lineas'][$i],
            'local_id' => $venta->local_id,
            'venta_item_id' => $linea->id,
            'descripcion' => $linea->descripcion,
            'cantidad' => $linea->cantidad,
        ]))->all();

        $comprobante->fill($this->facturador->firmar($comprobante, $items, $datos))->save();
        $comprobante->items()->saveMany($items);
        $serie->increment('ultimo_numero');
        EnviarComprobante::dispatch(EnvioSunat::para($comprobante)->id)->afterCommit();

        Auditoria::registrar('comprobante.emitido', $comprobante, null, [
            'codigo' => $comprobante->codigo(),
            'venta' => $venta->codigo(),
            'total' => $comprobante->total,
        ], $venta->local_id);

        return $comprobante;
    }

    /**
     * @param  DatosCliente  $cliente
     * @return array{cliente_tipo: DocumentoIdentidad, cliente_numero: string, cliente_nombre: string, cliente_direccion: ?string}
     */
    private function cliente(TipoDocumento $tipo, array $cliente, string $total): array
    {
        $documento = $cliente['tipo'];
        $numero = mb_strtoupper(trim((string) ($cliente['numero'] ?? '')));
        $nombre = trim((string) ($cliente['nombre'] ?? ''));
        $direccion = trim((string) ($cliente['direccion'] ?? ''));

        if ($tipo === TipoDocumento::Factura && $documento !== DocumentoIdentidad::Ruc) {
            throw new FacturacionRechazada('La factura necesita el RUC del cliente.');
        }

        if ($documento === DocumentoIdentidad::Ninguno && bccomp($total, self::BOLETA_SIN_IDENTIFICAR, 2) > 0) {
            throw new FacturacionRechazada('Una boleta de más de S/ '.self::BOLETA_SIN_IDENTIFICAR.' necesita el documento y el nombre del cliente.');
        }

        if (! $documento->acepta($numero)) {
            throw new FacturacionRechazada("Revisa el número de {$documento->etiqueta()}.");
        }

        if ($documento !== DocumentoIdentidad::Ninguno && mb_strlen($nombre) < 3) {
            throw new FacturacionRechazada($documento === DocumentoIdentidad::Ruc ? 'Escribe la razón social del cliente.' : 'Escribe el nombre del cliente.');
        }

        return [
            'cliente_tipo' => $documento,
            'cliente_numero' => $numero,
            'cliente_nombre' => mb_substr($nombre === '' ? 'CLIENTE VARIOS' : $nombre, 0, 200),
            'cliente_direccion' => $direccion === '' ? null : mb_substr($direccion, 0, 200),
        ];
    }

    private function datos(): DatosFiscales
    {
        $datos = DatosFiscales::actuales();

        if (blank($datos->direccion) || blank($datos->ubigeo)) {
            throw new FacturacionRechazada('Falta el domicilio fiscal de la empresa.');
        }

        if (blank($datos->certificado) || $datos->certificado_vence_at->isPast()) {
            throw new FacturacionRechazada('Falta un certificado digital vigente.');
        }

        return $datos;
    }
}
