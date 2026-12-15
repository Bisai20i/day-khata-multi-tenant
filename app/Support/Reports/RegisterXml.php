<?php

namespace App\Support\Reports;

use App\Models\CompanySetting;
use App\Support\Money\Money;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;

/**
 * Renders a register (see RegisterFormat) as an XML document: header, one
 * element per row with every column, then a totals block.
 *
 * Same conventions as TaxBookXml: built with DOM so every value is escaped and
 * only ever a text node, money is the exact 2-decimal string (never a float),
 * null is an empty element, dates are AD `Y-m-d`.
 *
 * The totals are a list of summary blocks. The block named `Totals` also
 * carries the row `Count` (every listed row, cancelled ones included) and,
 * when the caller passes it, `PostedCount` (the rows the money totals are
 * summed over - the Sales and Purchase Registers total posted documents only,
 * so the two counts differ whenever a document was cancelled). Any other
 * block (the Unified VAT Register's OutputVat, InputVat and NetVatPayable)
 * becomes its own element under the root.
 *
 * An `entry` column is written through RegisterFormat::entry(), so a posted
 * document reads `issued` exactly as in the VAT books.
 */
class RegisterXml
{
    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     * @param  list<array{node: string, label: string, values: array<string, string|int>}>  $summary
     */
    public static function render(string $slug, iterable $rows, array $summary, CompanySetting $company, string $from, string $to, ?string $branchLabel = null, ?int $postedCount = null): string
    {
        $format = RegisterFormat::for($slug);

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;

        $root = self::child($document, $document, $format['root']);

        $header = self::child($document, $root, 'Header');
        self::text($document, $header, 'Report', $format['title']);
        self::text($document, $header, 'CompanyName', $company->company_name);
        self::text($document, $header, 'CompanyPAN', $company->pan_vat_number);
        self::text($document, $header, 'From', $from);
        self::text($document, $header, 'To', $to);
        self::text($document, $header, 'Branch', $branchLabel);
        self::text($document, $header, 'GeneratedAt', Carbon::now()->toIso8601String());

        $body = self::child($document, $root, 'Rows');
        $count = 0;

        foreach ($rows as $row) {
            $node = self::child($document, $body, $format['row']);

            foreach ($format['columns'] as $column) {
                $value = $row[$column['key']] ?? null;

                self::text($document, $node, $column['element'], match ($column['type']) {
                    'money' => $value === null ? null : Money::of($value)->toString(),
                    'entry' => RegisterFormat::entry($value),
                    default => $value,
                });
            }

            $count++;
        }

        $totalsNode = self::child($document, $root, 'Totals');
        self::text($document, $totalsNode, 'Count', $count);

        if ($postedCount !== null) {
            self::text($document, $totalsNode, 'PostedCount', $postedCount);
        }

        foreach ($summary as $block) {
            $target = $block['node'] === 'Totals' ? $totalsNode : self::child($document, $root, $block['node']);

            foreach ($format['columns'] as $column) {
                if ($column['type'] === 'money' && isset($block['values'][$column['key']])) {
                    self::text($document, $target, $column['element'], Money::of($block['values'][$column['key']])->toString());
                }
            }
        }

        return (string) $document->saveXML();
    }

    private static function child(DOMDocument $document, DOMDocument|DOMElement $parent, string $name): DOMElement
    {
        /** @var DOMElement $element */
        $element = $parent->appendChild($document->createElement($name));

        return $element;
    }

    private static function text(DOMDocument $document, DOMElement $parent, string $name, mixed $value): void
    {
        $element = self::child($document, $parent, $name);

        if ($value === null) {
            return;
        }

        $element->appendChild($document->createTextNode(self::clean((string) $value)));
    }

    /**
     * Drops what XML 1.0 cannot carry. Invalid UTF-8 is scrubbed first: the
     * `/u` pattern fails outright on a malformed byte sequence (preg_replace
     * returns null), which would otherwise blank the whole value instead of
     * just the bad bytes. Same as Schedule5Xml::clean().
     */
    private static function clean(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');

        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
    }
}
