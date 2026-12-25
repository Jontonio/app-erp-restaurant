<?php

namespace App\Services\Facturacion;

use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Una hoja del Excel del contador. La primera fila lleva los títulos.
 */
class HojaControl extends DefaultValueBinder implements FromGenerator, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithStrictNullComparison, WithStyles, WithTitle
{
    /**
     * @param  array<string, array{0: int, 1?: string}>  $columnas  Ancho y formato por título
     * @param  \Closure(): iterable<list<string|int|float|null>>  $filas
     */
    public function __construct(private string $titulo, private array $columnas, private \Closure $filas) {}

    public function title(): string
    {
        return $this->titulo;
    }

    public function generator(): \Generator
    {
        yield array_keys($this->columnas);
        yield from ($this->filas)();
    }

    /**
     * @return array<string, int>
     */
    public function columnWidths(): array
    {
        return $this->porLetra(fn (array $columna): int => $columna[0]);
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return array_filter($this->porLetra(fn (array $columna): ?string => $columna[1] ?? null));
    }

    /**
     * El texto se guarda como texto: un DNI conserva sus ceros y un nombre que empiece
     * con "=" no se vuelve fórmula.
     */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');

        return [1 => ['font' => ['bold' => true]]];
    }

    /**
     * @template T
     *
     * @param  callable(array{0: int, 1?: string}): T  $valor
     * @return array<string, T>
     */
    private function porLetra(callable $valor): array
    {
        $columnas = array_values($this->columnas);

        return array_combine(array_slice(range('A', 'Z'), 0, count($columnas)), array_map($valor, $columnas));
    }
}
