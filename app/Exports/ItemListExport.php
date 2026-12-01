<?php

namespace App\Exports;

use App\Support\Money\Money;
use App\Support\Money\Quantity;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The Items list: one row per item. Rates, MRP, minimum and current stock are
 * exact-decimal strings until the cell; `toFloat()` is used at exactly that
 * boundary (C1) and nowhere else. A non-stockable item has no stock, so its
 * stock cell is blank.
 */
class ItemListExport extends DefaultValueBinder implements FromCollection, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithHeadings, WithStrictNullComparison, WithStyles, WithTitle
{
    /**
     * Barcode (G) and HS code (H) are identifiers, not numbers: keep them as
     * text so a long EAN is not turned into 8.9E+12 or loses leading digits.
     */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (in_array($cell->getColumn(), ['G', 'H'], true) && is_string($value) && $value !== '') {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /**
     * @param  list<array{name: string, category: ?string, subcategory: ?string, brand: ?string, unit: ?string, barcode: ?string, hs_code: ?string, stock: string, min_stock: string, purchase_rate: string, sale_rate: string, mrp: string, is_vatable: bool, is_stockable: bool, inventory_class: string, is_active: bool}>  $rows
     * @param  string|null  $stockScopeLabel  What the stock column covers in a multi-branch company, else null (no preamble line)
     */
    public function __construct(
        private readonly array $rows,
        private readonly ?string $stockScopeLabel = null,
    ) {}

    /**
     * @return Collection<int, list<string|float>>
     */
    public function collection(): Collection
    {
        $lines = collect();

        foreach ($this->rows as $index => $row) {
            $lines->push([
                $index + 1,
                $row['name'],
                $row['category'] ?? '',
                $row['subcategory'] ?? '',
                $row['brand'] ?? '',
                $row['unit'] ?? '',
                $row['barcode'] ?? '',
                $row['hs_code'] ?? '',
                $row['is_stockable'] ? Quantity::of($row['stock'])->toFloat() : '',
                Quantity::of($row['min_stock'])->toFloat(),
                Money::of($row['purchase_rate'])->toFloat(),
                Money::of($row['sale_rate'])->toFloat(),
                Money::of($row['mrp'])->toFloat(),
                $row['is_vatable'] ? 'Yes' : 'No',
                $row['is_stockable'] ? 'Yes' : 'No',
                $row['inventory_class'],
                $row['is_active'] ? 'Yes' : 'No',
            ]);
        }

        return $lines;
    }

    /**
     * @return list<list<string>>
     */
    public function headings(): array
    {
        $rows = [];

        if ($this->stockScopeLabel !== null) {
            $rows[] = [$this->stockScopeLabel];
            $rows[] = [''];
        }

        $rows[] = [
            'S.N.', 'Item', 'Category', 'Subcategory', 'Brand', 'Unit', 'Barcode', 'HS code',
            'Current stock', 'Min stock', 'Purchase rate', 'Selling rate', 'MRP',
            'VAT', 'Stockable', 'Class', 'Active',
        ];

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return [
            'I' => '#,##0.00##',
            'J' => '#,##0.00##',
            'K' => '#,##0.00##',
            'L' => '#,##0.00##',
            'M' => '#,##0.00##',
        ];
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $headingRow = count($this->headings());

        // The preamble sits in a merged cell so ShouldAutoSize does not widen column A.
        if ($headingRow > 1) {
            $sheet->mergeCells('A1:Q1');
        }

        return [$headingRow => ['font' => ['bold' => true]]];
    }

    public function title(): string
    {
        return 'Items';
    }
}
