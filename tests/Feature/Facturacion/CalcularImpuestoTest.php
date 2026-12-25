<?php

use App\Exceptions\FacturacionRechazada;
use App\Services\Facturacion\CalcularImpuesto;
use App\Services\Facturacion\ImporteEnLetras;

it('separa base e impuesto de un precio que ya lo incluye', function (string $total, string $tasa, string $base, string $impuesto) {
    expect(app(CalcularImpuesto::class)->handle([$total], '0', $tasa))
        ->toMatchArray(['gravado' => $base, 'impuesto' => $impuesto, 'total' => $total]);
})->with([
    'tasa especial 2026' => ['110.50', '10.50', '100.00', '10.50'],
    'tasa especial 2027' => ['115.00', '15.00', '100.00', '15.00'],
    'general' => ['118.00', '18.00', '100.00', '18.00'],
    'con redondeo' => ['48.80', '10.50', '44.16', '4.64'],
    'un céntimo' => ['0.01', '18.00', '0.01', '0.00'],
]);

it('reparte el descuento entre las líneas', function () {
    $calculo = app(CalcularImpuesto::class)->handle(['36.20', '12.60'], '4.88', '10.50');

    expect($calculo['total'])->toBe('43.92')
        ->and($calculo['gravado'])->toBe('39.75')
        ->and($calculo['lineas'][0])->toBe(['importe' => '36.20', 'valor' => '32.76', 'descuento' => '3.27', 'base' => '29.49', 'impuesto' => '3.09'])
        ->and($calculo['lineas'][1])->toBe(['importe' => '12.60', 'valor' => '11.40', 'descuento' => '1.14', 'base' => '10.26', 'impuesto' => '1.08']);
});

it('cuadra al céntimo en cualquier cuenta', function (string $tasa) {
    mt_srand(2027);

    for ($caso = 0; $caso < 1500; $caso++) {
        $importes = array_map(fn (): string => bcdiv((string) mt_rand(10, 30000), '100', 2), range(1, mt_rand(1, 25)));
        $suma = array_reduce($importes, fn (string $total, string $importe): string => bcadd($total, $importe, 2), '0');
        $descuento = $caso % 2 === 0 ? '0.00' : bcdiv(bcmul($suma, (string) mt_rand(1, 60), 2), '100', 2);
        $calculo = app(CalcularImpuesto::class)->handle($importes, $descuento, $tasa);
        $sumar = fn (string $campo): string => array_reduce($calculo['lineas'], fn (string $total, array $linea): string => bcadd($total, $linea[$campo], 2), '0');

        $cuadra = bccomp($calculo['total'], bcsub($suma, $descuento, 2), 2) === 0
            && bccomp(bcadd($calculo['gravado'], $calculo['impuesto'], 2), $calculo['total'], 2) === 0
            && bccomp($sumar('base'), $calculo['gravado'], 2) === 0
            && bccomp($sumar('impuesto'), $calculo['impuesto'], 2) === 0;

        foreach ($calculo['lineas'] as $linea) {
            $cuadra = $cuadra
                && bccomp(bcsub($linea['valor'], $linea['descuento'], 2), $linea['base'], 2) === 0
                && bccomp($linea['descuento'], '0', 2) >= 0
                // Cada línea respeta la tasa, salvo el céntimo del redondeo.
                && abs((float) $linea['base'] * (float) $tasa / 100 - (float) $linea['impuesto']) < 0.02;
        }

        if (! $cuadra) {
            $this->fail("No cuadra el caso {$caso}: ".json_encode([$importes, $descuento, $calculo]));
        }
    }

    expect($caso)->toBe(1500);
})->with(['10.50', '15.00', '18.00']);

it('no emite por cuentas o platos en cero', function (array $importes, string $descuento, string $mensaje) {
    expect(fn () => app(CalcularImpuesto::class)->handle($importes, $descuento, '10.50'))->toThrow(FacturacionRechazada::class, $mensaje);
})->with([
    'todo descontado' => [['20.00'], '20.00', 'sin importe'],
    'un plato en cero' => [['20.00', '0.10'], '20.05', 'deja un plato en cero'],
]);

it('escribe el importe en letras', function (string $importe, string $letras) {
    expect(ImporteEnLetras::de($importe))->toBe("SON {$letras} SOLES");
})->with([
    ['0.50', 'CERO CON 50/100'],
    ['21.00', 'VEINTIÚN CON 00/100'],
    ['100.10', 'CIEN CON 10/100'],
    ['131.05', 'CIENTO TREINTA Y UN CON 05/100'],
    ['1016.90', 'MIL DIECISÉIS CON 90/100'],
    ['21500.00', 'VEINTIÚN MIL QUINIENTOS CON 00/100'],
    ['2001000.00', 'DOS MILLONES MIL CON 00/100'],
]);
