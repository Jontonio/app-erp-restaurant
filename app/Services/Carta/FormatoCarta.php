<?php

namespace App\Services\Carta;

use App\Enums\CanalVenta;
use App\Models\Local;
use App\Models\Precio;
use App\Models\Producto;
use App\Models\Variante;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Excel para llenar o corregir la carta de un local. Trae los productos que ya existen
 * o, si no hay ninguno, dos ejemplos.
 */
class FormatoCarta extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithStyles, WithTitle
{
    public const COLUMNAS = [
        'Categoría', 'Producto', 'Presentación', 'Estación', 'Precio salón', 'Precio llevar', 'Precio delivery',
        'Nombre corto', 'Otros nombres', 'Descripción',
    ];

    public function __construct(private Local $local) {}

    public function title(): string
    {
        return 'Carta';
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return self::COLUMNAS;
    }

    /**
     * @return list<list<string|float|null>>
     */
    public function array(): array
    {
        $delLocal = fn ($query) => $query->where('local_id', $this->local->id);

        $filas = Producto::where('activo', true)
            ->with([
                'categoria',
                'sinonimos',
                'configuraciones' => $delLocal,
                'configuraciones.estacion',
                'variantes' => fn ($query) => $query->where('activo', true),
                'variantes.precios' => $delLocal,
            ])
            ->get()
            ->sortBy([['categoria.orden', 'asc'], ['categoria.id', 'asc'], ['nombre', 'asc']])
            ->flatMap(fn (Producto $producto): array => $producto->variantes->map(fn (Variante $variante): array => [
                $producto->categoria->nombre,
                $producto->nombre,
                $variante->nombre,
                $producto->configuraciones->first()?->estacion?->nombre,
                ...array_map(fn (CanalVenta $canal): ?float => $this->precio($variante, $canal), CanalVenta::cases()),
                $producto->nombre_corto,
                $producto->sinonimos->pluck('texto')->join(', '),
                $producto->descripcion,
            ])->all())
            ->values()
            ->all();

        return $filas ?: [
            ['Pollos a la brasa', 'Pollo a la brasa (ejemplo)', '1/4', 'Horno', 18.0, 19.0, 19.0, 'Pollo', 'brasa, pollito', null],
            ['Pollos a la brasa', 'Pollo a la brasa (ejemplo)', 'Entero', 'Horno', 62.0, 64.0, 64.0, null, null, null],
        ];
    }

    /**
     * El texto se guarda siempre como texto: "1/4" no es una fecha ni "=..." una fórmula.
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
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $ultima = HojaCarta::MAXIMO_FILAS + 1;
        // Presentaciones como texto en toda la columna, también en las filas nuevas.
        $sheet->getStyle("C2:C{$ultima}")->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle("E2:G{$ultima}")->getNumberFormat()->setFormatCode('0.00');
        $sheet->freezePane('A2');

        return [1 => ['font' => ['bold' => true]]];
    }

    private function precio(Variante $variante, CanalVenta $canal): ?float
    {
        $precio = $variante->precios->first(fn (Precio $precio): bool => $precio->canal === $canal)?->precio;

        return $precio === null ? null : (float) $precio;
    }
}
