<?php

namespace App\Services\Facturacion;

use App\Enums\RegimenIgv;
use App\Enums\TipoDocumento;
use App\Exceptions\FacturacionRechazada;
use App\Models\Auditoria;
use App\Models\Caja;
use App\Models\Comprobante;
use App\Models\DatosFiscales;
use App\Models\Empresa;
use App\Models\RegimenEmpresa;
use App\Models\Serie;
use App\Support\EmpresaActual;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Guarda lo que la empresa necesita para emitir, con auditoría y sin dejar secretos en ella.
 */
class ConfigurarFacturacion
{
    public function __construct(private LeerCertificado $leerCertificado) {}

    /**
     * Quién emite. El RUC solo cambia antes del primer comprobante con valor tributario; con
     * otro RUC, la clave SOL anterior ya no sirve y se borra.
     *
     * @param  array{ruc: string, razon_social: string, nombre_comercial: string|null}  $negocio
     */
    public function negocio(array $negocio): void
    {
        DB::transaction(function () use ($negocio): void {
            $empresa = Empresa::whereKey(app(EmpresaActual::class)->idObligatorio())->lockForUpdate()->firstOrFail();
            $antes = $empresa->only(['ruc', 'razon_social', 'nombre_comercial']);

            if ($empresa->ruc !== $negocio['ruc']) {
                if ($this->rucFijo()) {
                    throw new FacturacionRechazada("Ya hay comprobantes emitidos con el RUC {$empresa->ruc}. Para otro RUC se crea otra empresa.");
                }

                $datos = DatosFiscales::actuales();

                if ($datos->exists) {
                    $datos->fill([
                        'sol_usuario' => null,
                        'sol_clave' => null,
                        'certificado_con_ruc' => filled($datos->certificado) && $this->leerCertificado->mencionaRuc($datos->certificado, $negocio['ruc']),
                    ])->save();
                }
            }

            $empresa->update($negocio);
            Auditoria::registrar('facturacion.negocio', $empresa, $antes, $negocio);
        });
    }

    /**
     * Los comprobantes de prueba no fijan el RUC.
     */
    public function rucFijo(): bool
    {
        return Comprobante::where('prueba', false)->exists();
    }

    /**
     * @param  array{direccion: string, ubigeo: string, departamento: string, provincia: string, distrito: string}  $domicilio
     */
    public function domicilio(array $domicilio): void
    {
        $this->guardar('facturacion.domicilio', $domicilio, $domicilio);
    }

    public function claveSol(string $usuario, #[SensitiveParameter] string $clave): void
    {
        $this->guardar('facturacion.clave_sol', ['sol_usuario' => $usuario, 'sol_clave' => $clave], []);
    }

    /**
     * @param  array{certificado: string, certificado_titular: string, certificado_con_ruc: bool, certificado_vence_at: CarbonImmutable}  $certificado
     */
    public function certificado(#[SensitiveParameter] array $certificado): void
    {
        $this->guardar('facturacion.certificado', $certificado, [
            'titular' => $certificado['certificado_titular'],
            'vence' => $certificado['certificado_vence_at']->toDateString(),
        ]);
    }

    /**
     * El primer régimen puede empezar hoy; los siguientes, hoy o más adelante, para no
     * cambiar la tasa de días ya vendidos.
     */
    public function regimen(RegimenIgv $regimen, CarbonImmutable $desde): void
    {
        if ($desde->startOfDay()->isBefore(today())) {
            throw new FacturacionRechazada('El régimen debe empezar hoy o en una fecha futura.');
        }

        DB::transaction(function () use ($regimen, $desde): void {
            $guardado = RegimenEmpresa::where('desde', $desde->toDateString())->first() ?? new RegimenEmpresa(['desde' => $desde->toDateString()]);
            $antes = $guardado->exists ? ['regimen' => $guardado->regimen->value] : null;
            $guardado->fill(['regimen' => $regimen])->save();

            Auditoria::registrar('facturacion.regimen', $guardado, $antes, ['regimen' => $regimen->value, 'desde' => $desde->toDateString()]);
        });
    }

    public function quitarRegimen(RegimenEmpresa $regimen): void
    {
        if (! $regimen->desde->isFuture()) {
            throw new FacturacionRechazada('Ese régimen ya empezó. Agrega otro con una fecha nueva.');
        }

        DB::transaction(function () use ($regimen): void {
            Auditoria::registrar('facturacion.regimen_quitado', $regimen, ['regimen' => $regimen->regimen->value, 'desde' => $regimen->desde->toDateString()], null);
            $regimen->delete();
        });
    }

    /**
     * Crea en la caja las series electrónicas que le falten.
     */
    public function crearSeries(Caja $caja): void
    {
        DB::transaction(function () use ($caja): void {
            // Bloquear la empresa evita que dos cajas tomen el mismo nombre de serie.
            Empresa::whereKey($caja->empresa_id)->lockForUpdate()->firstOrFail();

            foreach (TipoDocumento::electronicos() as $tipo) {
                if (! Serie::where('caja_id', $caja->id)->where('tipo_documento', $tipo)->exists()) {
                    Serie::siguiente($caja, $tipo);
                }
            }
        });
    }

    /**
     * Continúa la numeración de otro sistema. Solo antes de emitir con la serie.
     */
    public function continuarSerie(Serie $serie, string $nombre, int $ultimoNumero): void
    {
        DB::transaction(function () use ($serie, $nombre, $ultimoNumero): void {
            $serie = Serie::whereKey($serie->id)->lockForUpdate()->firstOrFail();

            if (! $serie->tipo_documento->esElectronico() || $serie->usada()) {
                throw new FacturacionRechazada("La serie {$serie->serie} ya tiene documentos y no puede cambiarse.");
            }

            if (preg_match("/^{$serie->tipo_documento->letra()}[A-Z0-9]{3}$/", $nombre) !== 1) {
                throw new FacturacionRechazada("La serie debe tener 4 letras o números y empezar con {$serie->tipo_documento->letra()}.");
            }

            if (Serie::where('tipo_documento', $serie->tipo_documento)->where('serie', $nombre)->whereKeyNot($serie->id)->exists()) {
                throw new FacturacionRechazada("La serie {$nombre} ya la usa otra caja.");
            }

            $antes = $serie->only(['serie', 'numero_inicial']);
            $serie->forceFill(['serie' => $nombre, 'numero_inicial' => $ultimoNumero, 'ultimo_numero' => $ultimoNumero])->save();
            Auditoria::registrar('facturacion.serie', $serie, $antes, $serie->only(['serie', 'numero_inicial']), $serie->local_id);
        });
    }

    /**
     * Qué falta para emitir. Vacío si está todo.
     *
     * @return list<string>
     */
    public function pendientes(): array
    {
        $faltanSeries = Caja::where('activo', true)
            ->whereHas('series', fn ($series) => $series->whereIn('tipo_documento', TipoDocumento::electronicos()), '<', count(TipoDocumento::electronicos()))
            ->exists();

        return [
            ...$this->datosPendientes(),
            ...($faltanSeries || Caja::where('activo', true)->doesntExist() ? ['Series de cada caja'] : []),
        ];
    }

    /**
     * La caja puede dar boletas y facturas.
     */
    public function listaPara(Caja $caja): bool
    {
        $documentos = [TipoDocumento::Boleta, TipoDocumento::Factura];

        return $this->datosPendientes() === []
            && $caja->series()->whereIn('tipo_documento', $documentos)->where('activo', true)->count() === count($documentos);
    }

    /**
     * @return list<string>
     */
    private function datosPendientes(): array
    {
        $datos = DatosFiscales::actuales();

        return array_keys(array_filter([
            'Domicilio fiscal' => blank($datos->direccion) || blank($datos->ubigeo),
            'Régimen de IGV' => app(TasaVigente::class)->regimen(today()) === null,
            'Usuario y clave SOL' => blank($datos->sol_usuario) || blank($datos->sol_clave),
            'Certificado digital vigente' => blank($datos->certificado) || $datos->certificado_vence_at->isPast(),
        ]));
    }

    /**
     * @param  array<string, mixed>  $cambios
     * @param  array<string, mixed>  $visibles
     */
    private function guardar(string $accion, array $cambios, array $visibles): void
    {
        DB::transaction(function () use ($accion, $cambios, $visibles): void {
            Empresa::whereKey(app(EmpresaActual::class)->idObligatorio())->lockForUpdate()->firstOrFail();
            $datos = DatosFiscales::actuales();
            $datos->fill($cambios)->save();
            Auditoria::registrar($accion, $datos, null, $visibles);
        });
    }
}
