<?php

namespace App\Services\Vigilancia;

use App\Enums\EstadoEmpresa;
use App\Models\Empresa;
use App\Models\Local;
use App\Services\Facturacion\AvisosSunat;
use App\Services\Impresion\EstadoImpresion;
use App\Services\Respaldos\AlmacenRespaldos;
use App\Support\EmpresaActual;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Revisa lo que puede detenerse sin que nadie lo note en el momento.
 */
class EstadoSistema
{
    private const SEGUNDOS_TIEMPO_REAL = 3;

    public function __construct(
        private Latidos $latidos,
        private EmpresaActual $empresaActual,
        private AvisosSunat $sunat,
        private EstadoImpresion $impresion,
        private AlmacenRespaldos $respaldos,
    ) {}

    /**
     * @return list<Revision>
     */
    public function revisar(): array
    {
        return [
            $this->intentar('programador', 'Tareas programadas', $this->programador(...)),
            $this->intentar('cola', 'Cola de trabajos', $this->cola(...)),
            $this->intentar('tiempo-real', 'Tiempo real', $this->tiempoReal(...)),
            $this->intentar('disco', 'Espacio en disco', $this->disco(...)),
            $this->intentar('respaldos', 'Copias de seguridad', $this->copias(...)),
            ...$this->locales(),
        ];
    }

    private function programador(): Revision
    {
        $vivo = $this->latidos->vivo(Latidos::PROGRAMADOR);

        return new Revision('programador', 'Tareas programadas', $vivo ? null : 'Están detenidas: no salen los envíos a SUNAT ni las copias. '.$this->desde(Latidos::PROGRAMADOR), $this->desde(Latidos::PROGRAMADOR));
    }

    private function cola(): Revision
    {
        $fallidos = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();

        return new Revision('cola', 'Cola de trabajos', match (true) {
            ! $this->latidos->vivo(Latidos::COLA) => 'Está detenida: los comprobantes no llegan a SUNAT. '.$this->desde(Latidos::COLA),
            $fallidos > 0 => "Trabajos que fallaron en las últimas 24 horas: {$fallidos}. Revisa \"php artisan queue:failed\".",
            default => null,
        }, $this->desde(Latidos::COLA));
    }

    private function tiempoReal(): Revision
    {
        if (config('broadcasting.default') !== 'reverb') {
            return new Revision('tiempo-real', 'Tiempo real', null, 'No se usa Reverb en este servidor.');
        }

        // Directo al proceso: en la dirección pública, /up lo responde la aplicación.
        $servidor = config('reverb.servers.reverb');
        $host = $servidor['host'] === '0.0.0.0' ? '127.0.0.1' : $servidor['host'];
        $ruta = trim((string) $servidor['path'], '/');
        $direccion = "http://{$host}:{$servidor['port']}".($ruta === '' ? '' : "/{$ruta}").'/up';
        $responde = rescue(fn (): bool => Http::connectTimeout(self::SEGUNDOS_TIEMPO_REAL)->timeout(self::SEGUNDOS_TIEMPO_REAL)->get($direccion)->successful(), false, false);

        return new Revision('tiempo-real', 'Tiempo real', $responde ? null : 'Reverb no responde: los pedidos tardan más en aparecer en cocina y caja.', 'Reverb responde.');
    }

    private function disco(): Revision
    {
        $gigas = disk_free_space(storage_path()) / 1024 ** 3;
        $libre = 'Quedan '.number_format($gigas, 1).' GB libres.';

        return new Revision('disco', 'Espacio en disco', $gigas < config('vigilancia.disco_minimo_gb') ? "{$libre} Si se llena, la base de datos se detiene." : null, $libre);
    }

    private function copias(): Revision
    {
        // Su propio comando manda el correo una vez al día.
        return new Revision('respaldos', 'Copias de seguridad', $this->respaldos->problema(), 'Al día.', avisa: false);
    }

    /**
     * Problemas de cada local; si no hay ninguno, una sola línea por tema.
     *
     * @return list<Revision>
     */
    private function locales(): array
    {
        $problemas = ['sunat' => [], 'impresion' => []];

        // También las suspendidas: lo que ya emitieron se tiene que informar igual a SUNAT.
        foreach (Empresa::query()->lazyById() as $empresa) {
            $this->empresaActual->ejecutarComo($empresa, function () use ($empresa, &$problemas): void {
                foreach (Local::orderBy('id')->get() as $local) {
                    $lugar = "{$empresa->razon_social}, {$local->nombre}";
                    $problemas['sunat'][] = $this->intentar("sunat:{$local->id}", "SUNAT · {$lugar}", fn (): Revision => new Revision("sunat:{$local->id}", "SUNAT · {$lugar}", $this->problemaSunat($local)));

                    if ($empresa->estado === EstadoEmpresa::Activa && $local->activo) {
                        $problemas['impresion'][] = $this->intentar("impresion:{$local->id}", "Impresión · {$lugar}", fn (): Revision => new Revision("impresion:{$local->id}", "Impresión · {$lugar}", $this->impresion->de($local)['problema']));
                    }
                }
            });
        }

        $resumen = [];

        foreach (['sunat' => 'Envíos a SUNAT', 'impresion' => 'Impresión'] as $tema => $nombre) {
            $conProblema = array_values(array_filter($problemas[$tema], fn (Revision $revision): bool => $revision->problema !== null));
            array_push($resumen, ...($conProblema ?: [new Revision($tema, $nombre, null, 'Locales revisados: '.count($problemas[$tema]).'.')]));
        }

        return $resumen;
    }

    private function problemaSunat(Local $local): ?string
    {
        $avisos = $this->sunat->del($local);

        return match (true) {
            $avisos['por_vencer'] > 0 => "Comprobantes sin enviar con el plazo por terminar: {$avisos['por_vencer']}. El primero vence el {$avisos['vence']->format('d/m/Y')}.",
            $avisos['detenido'] => 'El envío automático está detenido.',
            default => null,
        };
    }

    /**
     * Una revisión que falla es un problema, y no impide hacer las demás.
     *
     * @param  Closure(): Revision  $revisar
     */
    private function intentar(string $clave, string $nombre, Closure $revisar): Revision
    {
        try {
            return $revisar();
        } catch (Throwable $e) {
            report($e);

            return new Revision($clave, $nombre, 'No se pudo revisar. El detalle está en el registro del servidor.');
        }
    }

    private function desde(string $proceso): string
    {
        $ultimo = $this->latidos->ultimo($proceso);

        return $ultimo === null ? 'Nunca dio señales.' : "Última señal: {$ultimo->format('d/m/Y H:i')}.";
    }
}
