<?php

namespace App\Support\Reports;

use App\Models\CompanySetting;
use App\Support\Money\Money;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;

/**
 * Renders a tax book (see TaxBookFormat) as an XML document: header, one
 * element per row with every column, and a totals block.
 *
 * Built with DOM so every value is escaped by the serializer and only ever
 * becomes a text node. Money is written as the exact 2-decimal string, never
 * a float; a null value is an empty element. Dates are written AD
 * (`Y-m-d`), the machine-readable form; the PDF shows BS.
 */
class TaxBookXml
{
    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $totals  Money totals keyed like the columns.
     */
    public static function render(string $slug, iterable $rows, array $totals, CompanySetting $company, string $from, string $to, ?string $branchLabel = null): string
    {
        $format = TaxBookFormat::for($slug);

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
                    default => $value,
                });
            }

            $count++;
        }

        $totalsNode = self::child($document, $root, 'Totals');
        self::text($document, $totalsNode, 'Count', $count);

        foreach ($format['columns'] as $column) {
            if ($column['type'] === 'money' && isset($totals[$column['key']])) {
                self::text($document, $totalsNode, $column['element'], Money::of($totals[$column['key']])->toString());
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
