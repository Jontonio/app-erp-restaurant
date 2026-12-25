<?php

namespace App\Services\Facturacion;

use App\Enums\DocumentoIdentidad;
use App\Enums\TipoResumen;
use App\Exceptions\FacturacionRechazada;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\Correccion;
use App\Models\DatosFiscales;
use App\Models\ResumenSunat;
use DOMDocument;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\DocumentInterface;
use Greenter\Model\Sale\BaseSale;
use Greenter\Model\Sale\Charge;
use Greenter\Model\Sale\Document;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\Note;
use Greenter\Model\Sale\SaleDetail;
use Greenter\Model\Summary\Summary;
use Greenter\Model\Summary\SummaryDetail;
use Greenter\Model\Voided\Voided;
use Greenter\Model\Voided\VoidedDetail;
use Greenter\See;
use Greenter\Xml\Builder\SummaryBuilder;
use Greenter\XMLSecLibs\Sunat\SignedXml;

/**
 * XML UBL 2.1 firmado con el certificado de la empresa, para enviarlo directo a SUNAT.
 */
class FacturadorGreenter implements FacturadorElectronico
{
    /** Catálogo 51: venta interna. */
    private const VENTA_INTERNA = '0101';

    /** Catálogo 07: gravado, operación onerosa. */
    private const GRAVADO = '10';

    /** Catálogo 53: descuento que reduce la base imponible de la línea. */
    private const DESCUENTO_DE_LINEA = '00';

    /** Catálogo 52: importe en letras. */
    private const IMPORTE_EN_LETRAS = '1000';

    /** Catálogo 19: la boleta se informa por primera vez. */
    private const ADICIONAR = '1';

    private const ANULAR = '3';

    private const CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    private const CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    public function firmar(Comprobante $comprobante, array $items, DatosFiscales $datos): array
    {
        return $this->firmado($this->venta($comprobante, $items, $datos), $datos);
    }

    public function firmarNota(Comprobante $nota, array $items, Comprobante $corregido, string $codigoMotivo, string $motivo, DatosFiscales $datos): array
    {
        $documento = (new Note)
            ->setCodMotivo($codigoMotivo)
            ->setDesMotivo($this->escapado($motivo))
            ->setTipDocAfectado($corregido->tipo_documento->codigoSunat())
            ->setNumDocfectado($corregido->codigo())
            ->setValorVenta((float) $nota->gravado)
            ->setSubTotal((float) $nota->total);
        $this->llenar($documento, $nota, $items, $datos);
        // La plantilla de la nota lo escribe aunque esté vacío, y SUNAT lo observa (4092).
        $emisor = $documento->getCompany();
        $emisor->setNombreComercial($emisor->getNombreComercial() ?: $emisor->getRazonSocial());

        return $this->firmado($documento, $datos);
    }

    public function firmarBaja(ResumenSunat $resumen, array $correcciones, DatosFiscales $datos): string
    {
        return $this->firmado((new Voided)
            ->setCorrelativo((string) $resumen->correlativo)
            ->setFecGeneracion($resumen->emision)
            ->setFecComunicacion($resumen->generado)
            ->setCompany((new Company)->setRuc($resumen->empresa->ruc)->setRazonSocial($this->texto($resumen->empresa->razon_social)))
            ->setDetails(array_map(fn (Correccion $correccion): VoidedDetail => (new VoidedDetail)
                ->setTipoDoc($correccion->comprobante->tipo_documento->codigoSunat())
                ->setSerie($correccion->comprobante->serie)
                ->setCorrelativo((string) $correccion->comprobante->numero)
                ->setDesMotivoBaja(mb_substr($this->texto($correccion->motivo), 0, 100)), $correcciones)), $datos)['xml'];
    }

    /**
     * @return array{xml: string, hash: string}
     */
    private function firmado(DocumentInterface $original, DatosFiscales $datos): array
    {
        $see = new See;
        $see->setBuilderOptions($this->plantillas());
        $see->setCertificate($datos->certificado);
        $xml = $see->getXmlSigned($original);

        $documento = new DOMDocument;

        if ($xml === null || ! @$documento->loadXML($xml)) {
            throw new FacturacionRechazada('No se pudo armar el comprobante electrónico.');
        }

        $hash = $documento->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', 'DigestValue')->item(0)?->textContent;

        return ['xml' => $xml, 'hash' => $hash ?? throw new FacturacionRechazada('No se pudo firmar el comprobante electrónico.')];
    }

    public function firmarResumen(ResumenSunat $resumen, array $boletas, DatosFiscales $datos): string
    {
        $documento = new DOMDocument;
        $documento->loadXML((string) (new SummaryBuilder($this->plantillas()))->build((new Summary)
            ->setFecGeneracion($resumen->emision)
            ->setFecResumen($resumen->generado)
            ->setCorrelativo((string) $resumen->correlativo)
            ->setCompany((new Company)->setRuc($resumen->empresa->ruc)->setRazonSocial($this->texto($resumen->empresa->razon_social)))
            ->setDetails(array_map(fn (Comprobante $boleta): SummaryDetail => $this->boletaDelResumen($boleta, $resumen->tipo === TipoResumen::Anulacion ? self::ANULAR : self::ADICIONAR), $boletas))));

        // SUNAT exige la tasa de cada línea (RS 000048-2026, error 2992) y Greenter no la pone.
        foreach (iterator_to_array($documento->getElementsByTagNameNS(self::CAC, 'TaxCategory')) as $i => $categoria) {
            $categoria->insertBefore($documento->createElementNS(self::CBC, 'cbc:Percent', $boletas[$i]->tasa()), $categoria->firstElementChild);
        }

        $firma = new SignedXml;
        $firma->setCertificate($datos->certificado);

        return $firma->signXml($documento->saveXML());
    }

    private function boletaDelResumen(Comprobante $boleta, string $estado): SummaryDetail
    {
        $corregido = $boleta->origen?->comprobante;

        return (new SummaryDetail)
            ->setDocReferencia($corregido === null ? null : (new Document)->setTipoDoc($corregido->tipo_documento->codigoSunat())->setNroDoc($corregido->codigo()))
            ->setTipoDoc($boleta->tipo_documento->codigoSunat())
            ->setSerieNro($boleta->codigo())
            ->setEstado($estado)
            ->setClienteTipo($boleta->cliente_tipo->value)
            ->setClienteNro($boleta->cliente_tipo === DocumentoIdentidad::Ninguno ? '00000000' : $boleta->cliente_numero)
            ->setTotal((float) $boleta->total)
            ->setMtoOperGravadas((float) $boleta->gravado)
            ->setMtoIGV((float) $boleta->impuesto);
    }

    /**
     * Sin auto_reload, tras actualizar Greenter seguiría usando sus plantillas viejas.
     *
     * @return array<string, mixed>
     */
    private function plantillas(): array
    {
        return ['autoescape' => false, 'cache' => storage_path('framework/cache/data/greenter'), 'auto_reload' => true];
    }

    /**
     * @param  list<ComprobanteItem>  $items
     */
    private function venta(Comprobante $comprobante, array $items, DatosFiscales $datos): Invoice
    {
        $venta = (new Invoice)
            ->setTipoOperacion(self::VENTA_INTERNA)
            ->setValorVenta((float) $comprobante->gravado)
            ->setSubTotal((float) $comprobante->total)
            ->setFormaPago(new FormaPagoContado);
        $this->llenar($venta, $comprobante, $items, $datos);

        return $venta;
    }

    /**
     * Lo que comparten la venta y la nota de crédito.
     *
     * @param  list<ComprobanteItem>  $items
     */
    private function llenar(BaseSale $documento, Comprobante $comprobante, array $items, DatosFiscales $datos): void
    {
        $documento->setUblVersion('2.1')
            ->setTipoDoc($comprobante->tipo_documento->codigoSunat())
            ->setSerie($comprobante->serie)
            ->setCorrelativo((string) $comprobante->numero)
            ->setFechaEmision($comprobante->emitido_at)
            ->setTipoMoneda('PEN')
            ->setCompany($this->emisor($comprobante, $datos))
            ->setClient($this->cliente($comprobante))
            ->setMtoOperGravadas((float) $comprobante->gravado)
            ->setMtoIGV((float) $comprobante->impuesto)
            ->setTotalImpuestos((float) $comprobante->impuesto)
            ->setMtoImpVenta((float) $comprobante->total)
            ->setDetails(array_map(fn (ComprobanteItem $item): SaleDetail => $this->linea($item, $comprobante->tasa()), $items))
            ->setLegends([(new Legend)->setCode(self::IMPORTE_EN_LETRAS)->setValue(ImporteEnLetras::de($comprobante->total))]);
    }

    private function emisor(Comprobante $comprobante, DatosFiscales $datos): Company
    {
        $empresa = $comprobante->empresa;

        return (new Company)
            ->setRuc($empresa->ruc)
            ->setRazonSocial($this->texto($empresa->razon_social))
            ->setNombreComercial($empresa->nombre_comercial === null ? null : $this->texto($empresa->nombre_comercial))
            ->setAddress((new Address)
                ->setUbigueo($datos->ubigeo)
                ->setCodigoPais('PE')
                ->setDepartamento($this->escapado($datos->departamento))
                ->setProvincia($this->escapado($datos->provincia))
                ->setDistrito($this->escapado($datos->distrito))
                ->setDireccion($this->texto($datos->direccion))
                ->setCodLocal($comprobante->local->codigo_sunat));
    }

    private function cliente(Comprobante $comprobante): Client
    {
        $cliente = (new Client)
            ->setTipoDoc($comprobante->cliente_tipo->value)
            ->setNumDoc($comprobante->cliente_tipo === DocumentoIdentidad::Ninguno ? '00000000' : $comprobante->cliente_numero)
            ->setRznSocial($this->texto($comprobante->cliente_nombre));

        if ($comprobante->cliente_direccion !== null) {
            $cliente->setAddress((new Address)->setCodigoPais('PE')->setDireccion($this->texto($comprobante->cliente_direccion)));
        }

        return $cliente;
    }

    private function linea(ComprobanteItem $item, string $tasa): SaleDetail
    {
        $linea = (new SaleDetail)
            ->setUnidad('NIU')
            ->setCantidad($item->cantidad)
            ->setDescripcion($this->texto($item->descripcion))
            ->setMtoValorUnitario((float) bcdiv($item->valor, (string) $item->cantidad, 10))
            ->setMtoPrecioUnitario((float) bcdiv($item->neto(), (string) $item->cantidad, 10))
            ->setMtoValorVenta((float) $item->base)
            ->setMtoBaseIgv((float) $item->base)
            ->setPorcentajeIgv((float) $tasa)
            ->setIgv((float) $item->impuesto)
            ->setTotalImpuestos((float) $item->impuesto)
            ->setTipAfeIgv(self::GRAVADO);

        if (bccomp($item->descuento, '0', 2) > 0) {
            $linea->setDescuentos([(new Charge)
                ->setCodTipo(self::DESCUENTO_DE_LINEA)
                ->setFactor((float) bcdiv($item->descuento, $item->valor, 5))
                ->setMonto((float) $item->descuento)
                ->setMontoBase((float) $item->valor)]);
        }

        return $linea;
    }

    /**
     * Las plantillas de Greenter ponen los textos en CDATA sin protegerlos.
     */
    private function texto(string $texto): string
    {
        $limpio = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', str_replace(']]>', ']] >', $texto));

        return trim((string) preg_replace('/\s+/u', ' ', (string) $limpio));
    }

    /**
     * Para los campos que esas plantillas dejan fuera de CDATA.
     */
    private function escapado(string $texto): string
    {
        return htmlspecialchars($this->texto($texto), ENT_XML1 | ENT_QUOTES);
    }
}
