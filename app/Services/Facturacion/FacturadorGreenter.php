<?php

namespace App\Services\Facturacion;

use App\Enums\DocumentoIdentidad;
use App\Exceptions\FacturacionRechazada;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\DatosFiscales;
use DOMDocument;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\Sale\Charge;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\SaleDetail;
use Greenter\See;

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

    public function firmar(Comprobante $comprobante, array $items, DatosFiscales $datos): array
    {
        $see = new See;
        // Sin auto_reload, tras actualizar Greenter seguiría usando sus plantillas viejas.
        $see->setBuilderOptions(['cache' => storage_path('framework/cache/data/greenter'), 'auto_reload' => true]);
        $see->setCertificate($datos->certificado);
        $xml = $see->getXmlSigned($this->venta($comprobante, $items, $datos));

        $documento = new DOMDocument;

        if ($xml === null || ! @$documento->loadXML($xml)) {
            throw new FacturacionRechazada('No se pudo armar el comprobante electrónico.');
        }

        $hash = $documento->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', 'DigestValue')->item(0)?->textContent;

        return ['xml' => $xml, 'hash' => $hash ?? throw new FacturacionRechazada('No se pudo firmar el comprobante electrónico.')];
    }

    /**
     * @param  list<ComprobanteItem>  $items
     */
    private function venta(Comprobante $comprobante, array $items, DatosFiscales $datos): Invoice
    {
        $venta = (new Invoice)
            ->setTipoOperacion(self::VENTA_INTERNA)
            ->setValorVenta((float) $comprobante->gravado)
            ->setSubTotal((float) $comprobante->total);

        $venta->setUblVersion('2.1')
            ->setTipoDoc($comprobante->tipo_documento->codigoSunat())
            ->setSerie($comprobante->serie)
            ->setCorrelativo((string) $comprobante->numero)
            ->setFechaEmision($comprobante->emitido_at)
            ->setFormaPago(new FormaPagoContado)
            ->setTipoMoneda('PEN')
            ->setCompany($this->emisor($comprobante, $datos))
            ->setClient($this->cliente($comprobante))
            ->setMtoOperGravadas((float) $comprobante->gravado)
            ->setMtoIGV((float) $comprobante->impuesto)
            ->setTotalImpuestos((float) $comprobante->impuesto)
            ->setMtoImpVenta((float) $comprobante->total)
            ->setDetails(array_map(fn (ComprobanteItem $item): SaleDetail => $this->linea($item, $comprobante->tasa()), $items))
            ->setLegends([(new Legend)->setCode(self::IMPORTE_EN_LETRAS)->setValue(ImporteEnLetras::de($comprobante->total))]);

        return $venta;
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
