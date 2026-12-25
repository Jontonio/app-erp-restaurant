<?php

namespace App\Services\Reportes;

use App\Services\Facturacion\HojaControl;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * Excel de un reporte: una hoja por tabla, con las mismas columnas que la pantalla.
 */
class LibroReporte implements Export, WithMultipleSheets
{
    public const SOLES = '#,##0.00';

    public const COSTO = '#,##0.0000';

    public const FECHA = 'dd/mm/yyyy hh:mm';

    /**
     * @param  list<HojaControl>  $hojas
     */
    public function __construct(private array $hojas) {}

    /**
     * @return list<HojaControl>
     */
    public function sheets(): array
    {
        return $this->hojas;
    }

    /**
     * Fecha y hora como número de Excel, para que se pueda ordenar y filtrar.
     */
    public static function fecha(\DateTimeInterface $fecha): float
    {
        return (float) Date::PHPToExcel($fecha);
    }

    /**
     * Importe como número; nulo queda en blanco ("sin costo"), no como cero.
     */
    public static function numero(?string $valor): ?float
    {
        return $valor === null ? null : (float) $valor;
    }
}
