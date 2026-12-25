<?php

namespace App\Services\Impresion;

/**
 * Arma un ticket en ESC/POS, el lenguaje común de las ticketeras térmicas.
 */
class TicketTermico
{
    private const ESC = "\x1B";

    private const GS = "\x1D";

    private string $contenido;

    public function __construct(private int $columnas = 48)
    {
        // Reinicia, sale del modo chino que traen algunas marcas y elige la página 850 (tildes y ñ).
        $this->contenido = self::ESC.'@'."\x1C.".self::ESC."t\x02";
    }

    public function texto(string $texto, bool $negrita = false, string $sangria = ''): self
    {
        return $this->formato($negrita ? 0x08 : 0, fn () => $this->lineas($texto, $this->columnas, $sangria));
    }

    /**
     * Letra del doble de alto, para leer de lejos en la cocina.
     */
    public function alto(string $texto, string $sangria = ''): self
    {
        return $this->formato(0x18, fn () => $this->lineas($texto, $this->columnas, $sangria));
    }

    public function centro(string $texto, bool $grande = false): self
    {
        $this->contenido .= self::ESC."a\x01";
        // El doble de ancho deja la mitad de letras por línea.
        $this->formato($grande ? 0x38 : 0, fn () => $this->lineas($texto, $grande ? intdiv($this->columnas, 2) : $this->columnas));
        $this->contenido .= self::ESC."a\x00";

        return $this;
    }

    /**
     * Texto a la izquierda e importe a la derecha.
     */
    public function fila(string $izquierda, string $derecha, bool $negrita = false): self
    {
        [$izquierda, $derecha] = [$this->limpiar($izquierda), $this->limpiar($derecha)];
        $ancho = max(1, $this->columnas - mb_strlen($derecha) - 1);
        $lineas = $this->partir($izquierda, $ancho);
        $ultima = array_pop($lineas) ?? '';

        return $this->formato($negrita ? 0x18 : 0, function () use ($lineas, $ultima, $derecha): void {
            foreach ($lineas as $linea) {
                $this->escribir($linea);
            }

            $this->escribir($ultima.str_repeat(' ', max(1, $this->columnas - mb_strlen($ultima) - mb_strlen($derecha))).$derecha);
        });
    }

    public function linea(): self
    {
        $this->escribir(str_repeat('-', $this->columnas));

        return $this;
    }

    /**
     * Código QR modelo 2 con corrección de error Q, que dibuja la propia ticketera.
     */
    public function qr(string $datos): self
    {
        $orden = fn (string $parametros): string => self::GS.'(k'.pack('v', strlen($parametros)).$parametros;

        $this->contenido .= self::ESC."a\x01"
            .$orden("1A2\x00")
            .$orden("1C\x05")
            .$orden('1E2')
            .$orden('1P0'.$datos)
            .$orden('1Q0')
            .self::ESC."a\x00\n";

        return $this;
    }

    /**
     * Avanza el papel hasta la cuchilla y corta. El ticket no debe llevar nada más.
     */
    public function cortar(): string
    {
        return $this->contenido."\n\n".self::GS."VB\x03";
    }

    /**
     * El mismo ticket con un aviso arriba, para que nadie lo prepare o cobre dos veces.
     */
    public static function reimpresion(string $contenido): string
    {
        return self::ESC.'@'.self::ESC."a\x01".self::ESC."!\x18*** REIMPRESION ***\n".$contenido;
    }

    private function formato(int $modo, callable $escribir): self
    {
        $this->contenido .= self::ESC.'!'.chr($modo);
        $escribir();
        $this->contenido .= self::ESC."!\x00";

        return $this;
    }

    private function lineas(string $texto, int $ancho, string $sangria = ''): void
    {
        foreach ($this->partir($this->limpiar($texto), $ancho - mb_strlen($sangria)) as $linea) {
            $this->escribir($sangria.$linea);
        }
    }

    /**
     * Corta por palabras; una palabra más larga que la línea se parte.
     *
     * @return list<string>
     */
    private function partir(string $texto, int $ancho): array
    {
        $lineas = [];
        $actual = '';

        foreach (explode(' ', $texto) as $palabra) {
            if ($actual !== '' && mb_strlen("{$actual} {$palabra}") > $ancho) {
                $lineas[] = $actual;
                $actual = '';
            }

            $actual = $actual === '' ? $palabra : "{$actual} {$palabra}";

            while (mb_strlen($actual) > $ancho) {
                $lineas[] = mb_substr($actual, 0, $ancho);
                $actual = mb_substr($actual, $ancho);
            }
        }

        $lineas[] = $actual;

        return $lineas;
    }

    /**
     * Una nota escrita por una persona no puede llevar órdenes para la ticketera.
     */
    private function limpiar(string $texto): string
    {
        return trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $texto));
    }

    private function escribir(string $linea): void
    {
        $this->contenido .= mb_convert_encoding($linea, 'CP850', 'UTF-8')."\n";
    }
}
