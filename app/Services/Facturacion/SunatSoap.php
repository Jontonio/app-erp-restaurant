<?php

namespace App\Services\Facturacion;

use App\Enums\ResultadoSunat;
use App\Models\Comprobante;
use App\Models\DatosFiscales;
use App\Models\Empresa;
use App\Models\ResumenSunat;
use Closure;
use Greenter\Model\Response\BaseResult;
use Greenter\Model\Response\BillResult;
use Greenter\Model\Response\SummaryResult;
use Greenter\Ws\Services\BaseSunat;
use Greenter\Ws\Services\BillSender;
use Greenter\Ws\Services\ConsultCdrService;
use Greenter\Ws\Services\ExtService;
use Greenter\Ws\Services\SoapClient;
use Greenter\Ws\Services\SummarySender;
use Greenter\Ws\Services\SunatEndpoints;
use Greenter\Ws\Services\WsdlProvider;
use Throwable;

/**
 * Envío directo a los servicios web de SUNAT.
 *
 * Un comprobante de prueba solo puede ir al ambiente de pruebas, diga lo que diga la
 * configuración, y ahí se usa el usuario público de SUNAT, nunca la clave SOL.
 */
class SunatSoap implements CanalSunat
{
    private const USUARIO_DE_PRUEBAS = 'MODDATOS';

    private const CLAVE_DE_PRUEBAS = 'moddatos';

    private const SEGUNDOS_PARA_CONECTAR = 10;

    private const SEGUNDOS_PARA_RESPONDER = 30;

    /** El comprobante o el nombre del archivo ya fue presentado. */
    private const REPETIDO = ['0402', '1033'];

    /** Consulta de CDR: aceptado, rechazado, dado de baja y no registrado. */
    private const CONSULTA_ACEPTADO = '0001';

    private const CONSULTA_RECHAZADO = '0002';

    private const CONSULTA_NO_EXISTE = '0011';

    private const TICKET_INEXISTENTE = '0127';

    public function enviar(Comprobante $comprobante): RespuestaSunat
    {
        return $this->llamar($comprobante->empresa, $comprobante->prueba, new BillSender, function (BillSender $servicio) use ($comprobante): RespuestaSunat {
            $nombre = "{$comprobante->empresa->ruc}-{$comprobante->tipo_documento->codigoSunat()}-{$comprobante->codigo()}";

            return $this->interpretar($servicio->send($nombre, $comprobante->xml));
        });
    }

    public function consultar(Comprobante $comprobante): RespuestaSunat
    {
        if ($comprobante->prueba) {
            return new RespuestaSunat(ResultadoSunat::NoExiste);
        }

        return $this->llamar($comprobante->empresa, false, new ConsultCdrService, function (ConsultCdrService $servicio) use ($comprobante): RespuestaSunat {
            $resultado = $servicio->getStatusCdr($comprobante->empresa->ruc, $comprobante->tipo_documento->codigoSunat(), $comprobante->serie, $comprobante->numero);

            if ($resultado->getCdrResponse() !== null || ! $resultado->isSuccess()) {
                return $this->interpretar($resultado);
            }

            $codigo = str_pad((string) $resultado->getCode(), 4, '0', STR_PAD_LEFT);

            return new RespuestaSunat(match ($codigo) {
                self::CONSULTA_ACEPTADO => ResultadoSunat::Aceptado,
                self::CONSULTA_RECHAZADO => ResultadoSunat::Rechazado,
                self::CONSULTA_NO_EXISTE => ResultadoSunat::NoExiste,
                default => ResultadoSunat::Revisar,
            }, $codigo, $resultado->getMessage());
        }, SunatEndpoints::FE_CONSULTA_CDR, WsdlProvider::getConsultPath());
    }

    public function enviarResumen(ResumenSunat $resumen): RespuestaSunat
    {
        return $this->llamar($resumen->empresa, $resumen->prueba, new SummarySender, fn (SummarySender $servicio): RespuestaSunat => $this->interpretar(
            $servicio->send("{$resumen->empresa->ruc}-{$resumen->codigo()}", $resumen->xml),
        ));
    }

    public function consultarResumen(ResumenSunat $resumen): RespuestaSunat
    {
        return $this->llamar($resumen->empresa, $resumen->prueba, new ExtService, function (ExtService $servicio) use ($resumen): RespuestaSunat {
            $resultado = $servicio->getStatus($resumen->ticket);

            return (int) $resultado->getCode() === 98
                ? new RespuestaSunat(ResultadoSunat::EnProceso, '98', 'SUNAT todavía lo está procesando.')
                : $this->interpretar($resultado);
        });
    }

    /**
     * @template T of BaseSunat
     *
     * @param  T  $servicio
     * @param  Closure(T): RespuestaSunat  $llamada
     */
    private function llamar(Empresa $empresa, bool $prueba, BaseSunat $servicio, Closure $llamada, string $url = SunatEndpoints::FE_PRODUCCION, string $wsdl = ''): RespuestaSunat
    {
        [$usuario, $clave] = $prueba ? [self::USUARIO_DE_PRUEBAS, self::CLAVE_DE_PRUEBAS] : $this->claveSol();

        if (blank($usuario) || blank($clave)) {
            return new RespuestaSunat(ResultadoSunat::Reintentar, null, 'Falta el usuario y la clave SOL en Facturación.');
        }

        $espera = ini_set('default_socket_timeout', (string) self::SEGUNDOS_PARA_RESPONDER);

        try {
            // Con parámetros propios: los de Greenter no comprueban el certificado del servidor.
            $cliente = new SoapClient($wsdl, ['connection_timeout' => self::SEGUNDOS_PARA_CONECTAR, 'exceptions' => true]);
            $cliente->setService($prueba ? SunatEndpoints::FE_BETA : $url);
            $cliente->setCredentials($empresa->ruc.$usuario, $clave);
            $servicio->setClient($cliente);

            return $llamada($servicio);
        } catch (Throwable $e) {
            report($e);

            return new RespuestaSunat(ResultadoSunat::SinRespuesta, null, 'No se entendió la respuesta de SUNAT.');
        } finally {
            ini_set('default_socket_timeout', (string) $espera);
        }
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function claveSol(): array
    {
        $datos = DatosFiscales::actuales();

        return [$datos->sol_usuario, $datos->sol_clave];
    }

    private function interpretar(BaseResult $resultado): RespuestaSunat
    {
        if ($resultado instanceof SummaryResult && $resultado->isSuccess()) {
            return filled($resultado->getTicket())
                ? new RespuestaSunat(ResultadoSunat::EnProceso, ticket: $resultado->getTicket())
                : new RespuestaSunat(ResultadoSunat::SinRespuesta, null, 'SUNAT no dio el ticket del resumen.');
        }

        if ($resultado instanceof BillResult && $resultado->getCdrResponse() !== null) {
            $cdr = $resultado->getCdrResponse();

            return new RespuestaSunat(
                $cdr->isAccepted() && $cdr->getCode() !== null && $cdr->getCode() !== '' ? ResultadoSunat::Aceptado : self::porCodigo($cdr->getCode()),
                $cdr->getCode(),
                $cdr->getDescription(),
                array_values($cdr->getNotes() ?? []),
                $resultado->getCdrZip(),
            );
        }

        $codigo = $resultado->getError()?->getCode();

        return new RespuestaSunat(self::porCodigo($codigo), mb_substr((string) $codigo, 0, 20), $resultado->getError()?->getMessage() ?: 'SUNAT no respondió.');
    }

    /**
     * Tabla de códigos de SUNAT: 0100 a 0999 son fallas del servicio o de la clave, 1000 a 1999
     * errores del archivo y 2000 a 3999 rechazos.
     */
    public static function porCodigo(?string $codigo): ResultadoSunat
    {
        if (preg_match('/^\d{3,4}$/', (string) $codigo) !== 1) {
            return ResultadoSunat::SinRespuesta;
        }

        $codigo = str_pad((string) $codigo, 4, '0', STR_PAD_LEFT);

        return match (true) {
            in_array($codigo, self::REPETIDO, true) => ResultadoSunat::Repetido,
            $codigo === self::TICKET_INEXISTENTE => ResultadoSunat::Revisar,
            $codigo < '1000' => ResultadoSunat::Reintentar,
            $codigo < '2000' => ResultadoSunat::Revisar,
            $codigo < '4000' => ResultadoSunat::Rechazado,
            default => ResultadoSunat::Revisar,
        };
    }
}
