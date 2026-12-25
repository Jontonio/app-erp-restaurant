<?php

namespace App\Services\Facturacion;

use App\Exceptions\FacturacionRechazada;

/**
 * Separa base e impuesto de importes que ya lo incluyen. Trabaja en céntimos enteros:
 * el total se redondea una vez y se reparte entre las líneas, así todo suma exacto.
 *
 * @phpstan-type LineaCalculada array{importe: string, valor: string, descuento: string, base: string, impuesto: string}
 */
class CalcularImpuesto
{
    /**
     * @param  non-empty-list<string>  $importes  Importe de cada línea, con impuesto y antes del descuento
     * @param  string  $descuento  Descuento de toda la cuenta, con impuesto
     * @param  string  $tasa  Porcentaje de IGV más IPM
     * @return array{gravado: string, impuesto: string, total: string, lineas: non-empty-list<LineaCalculada>}
     */
    public function handle(array $importes, string $descuento, string $tasa): array
    {
        $brutos = array_map($this->centimos(...), $importes);
        $suma = array_sum($brutos);
        $rebaja = $this->centimos($descuento);
        $total = $suma - $rebaja;

        if ($rebaja < 0 || $total <= 0) {
            throw new FacturacionRechazada('Una cuenta sin importe por cobrar no lleva comprobante.');
        }

        $rebajas = $this->repartir($rebaja, $brutos, $suma);
        $netos = array_map(fn (int $bruto, int $menos): int => $bruto - $menos, $brutos, $rebajas);

        if (min($netos) <= 0) {
            throw new FacturacionRechazada('El descuento deja un plato en cero: no se puede poner en un comprobante.');
        }

        // Con tasa 10.50 %, la base es el total por 10000 / 11050.
        $divisor = 10000 + $this->centimos($tasa);
        $gravado = $this->sinImpuesto($total, $divisor);
        $bases = $this->repartir($gravado, $netos, $total);
        $lineas = [];

        foreach ($netos as $i => $neto) {
            $valor = $rebajas[$i] === 0 ? $bases[$i] : max($bases[$i], $this->sinImpuesto($brutos[$i], $divisor));
            $lineas[] = [
                'importe' => $this->soles($brutos[$i]),
                'valor' => $this->soles($valor),
                'descuento' => $this->soles($valor - $bases[$i]),
                'base' => $this->soles($bases[$i]),
                'impuesto' => $this->soles($neto - $bases[$i]),
            ];
        }

        return ['gravado' => $this->soles($gravado), 'impuesto' => $this->soles($total - $gravado), 'total' => $this->soles($total), 'lineas' => $lineas];
    }

    /**
     * Reparte en proporción a los pesos. Los céntimos que sobran van a las líneas que más perdieron al redondear.
     *
     * @param  non-empty-list<int>  $pesos
     * @return non-empty-list<int>
     */
    private function repartir(int $monto, array $pesos, int $suma): array
    {
        $partes = array_map(fn (int $peso): int => intdiv($monto * $peso, $suma), $pesos);
        $restos = array_map(fn (int $peso): int => ($monto * $peso) % $suma, $pesos);
        arsort($restos);

        foreach (array_slice(array_keys($restos), 0, $monto - array_sum($partes)) as $i) {
            $partes[$i]++;
        }

        return $partes;
    }

    private function sinImpuesto(int $centimos, int $divisor): int
    {
        return intdiv(2 * $centimos * 10000 + $divisor, 2 * $divisor);
    }

    private function centimos(string $soles): int
    {
        return (int) bcmul($soles, '100', 0);
    }

    private function soles(int $centimos): string
    {
        return bcdiv((string) $centimos, '100', 2);
    }
}
