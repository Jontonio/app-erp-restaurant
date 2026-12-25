<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoSunat;
use App\Enums\TipoCorreccion;
use App\Enums\TipoDocumento;
use App\Enums\TipoResumen;
use App\Exceptions\FacturacionRechazada;
use App\Models\Auditoria;
use App\Models\Comprobante;
use App\Models\Correccion;
use App\Models\DatosFiscales;
use App\Models\Empresa;
use App\Models\ResumenSunat;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Arma los archivos de baja. SUNAT solo da de baja lo que ya aceptó, así que cada una espera
 * a su comprobante. Los manda EnviarResumenes, igual que un resumen diario.
 */
class EnviarBajas
{
    private const LINEAS = 100;

    public function __construct(private FacturadorElectronico $facturador, private EmpresaActual $empresa) {}

    public function preparar(): void
    {
        $this->cerrarSinTramite();

        while ($this->porInformar()->exists() && DB::transaction(fn (): bool => $this->armar())) {
            // Un archivo por cada día de emisión y clase de documento.
        }
    }

    /**
     * Vuelve a mandar una baja que SUNAT no aceptó, por pedido de una persona.
     *
     * @throws FacturacionRechazada
     */
    public function reintentar(Correccion $correccion): void
    {
        DB::transaction(function () use ($correccion): void {
            $correccion = Correccion::whereKey($correccion->id)->lockForUpdate()->firstOrFail();

            if ($correccion->estado !== EstadoSunat::Revisar) {
                throw new FacturacionRechazada('Esa baja no está por revisar.');
            }

            Auditoria::registrar('sunat.reintento', $correccion, ['estado' => $correccion->estado->value, 'codigo' => $correccion->codigo], null, $correccion->local_id);
            $correccion->update(['estado' => EstadoSunat::Pendiente, 'resumen_id' => null, 'codigo' => null, 'mensaje' => null, 'respondido_at' => null]);
        });
    }

    /**
     * Las de comprobantes que SUNAT nunca aceptó no se informan, y las que pasaron su plazo tampoco.
     */
    private function cerrarSinTramite(): void
    {
        $this->pendientes()
            ->whereHas('comprobante.envioSunat', fn ($query) => $query->whereIn('estado', [EstadoSunat::Rechazado, EstadoSunat::Vencido]))
            ->update(['tipo' => TipoCorreccion::SinEfecto, 'estado' => null]);
        $this->pendientes()
            ->where('vence_at', '<', now())
            ->update(['estado' => EstadoSunat::Vencido, 'mensaje' => 'Pasó el último día para dar de baja.', 'respondido_at' => now()]);
    }

    private function armar(): bool
    {
        $empresa = Empresa::whereKey($this->empresa->idObligatorio())->lockForUpdate()->firstOrFail();
        $correcciones = $this->porInformar()->with(['comprobante' => fn ($query) => $query->select(Comprobante::PARA_RESUMEN)->with('origen')])->orderBy('id')->limit(self::LINEAS)->lockForUpdate()->get();

        if ($correcciones->isEmpty()) {
            return false;
        }

        $clase = fn (Correccion $correccion): array => [$correccion->comprobante->tipo_documento, $correccion->comprobante->prueba, $correccion->comprobante->emitido_at->toDateString()];
        $primera = $clase($correcciones->first());
        $correcciones = $correcciones->filter(fn (Correccion $correccion): bool => $clase($correccion) === $primera)->values();

        $resumen = ResumenSunat::nuevo($empresa, $primera[0] === TipoDocumento::Factura ? TipoResumen::Baja : TipoResumen::Anulacion, $primera[2], $primera[1]);
        $datos = DatosFiscales::actuales();
        $resumen->xml = $resumen->tipo === TipoResumen::Baja
            ? $this->facturador->firmarBaja($resumen, $correcciones->all(), $datos)
            : $this->facturador->firmarResumen($resumen, $correcciones->map(fn (Correccion $correccion): Comprobante => $correccion->comprobante)->all(), $datos);
        $resumen->save();
        Correccion::whereKey($correcciones->modelKeys())->update(['resumen_id' => $resumen->id, 'mensaje' => "Va en {$resumen->codigo()}."]);

        return true;
    }

    /**
     * @return Builder<Correccion>
     */
    private function porInformar(): Builder
    {
        return $this->pendientes()
            ->whereHas('comprobante.envioSunat', fn ($query) => $query
                ->where('estado', EstadoSunat::Aceptado)
                ->when(! EnviarASunat::permitido(false), fn ($query) => $query->where('prueba', true)));
    }

    /**
     * @return Builder<Correccion>
     */
    private function pendientes(): Builder
    {
        return Correccion::where('estado', EstadoSunat::Pendiente)->whereNull('resumen_id');
    }
}
