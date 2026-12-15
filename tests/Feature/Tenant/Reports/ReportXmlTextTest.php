<?php

use App\Models\CompanySetting;
use App\Support\Reports\RegisterFormat;
use App\Support\Reports\RegisterXml;
use App\Support\Reports\TaxBookFormat;
use App\Support\Reports\TaxBookXml;

/**
 * Text and entry handling of the register / tax book XML renderers, without
 * a database: an unsaved CompanySetting is all the header needs.
 */
function reportXmlTextCompany(): CompanySetting
{
    return new CompanySetting(['company_name' => "Acme\x01 & Sons", 'pan_vat_number' => '301234567']);
}

test('the tax book XML scrubs invalid UTF-8 and control characters instead of blanking the value', function () {
    $xml = TaxBookXml::render(
        TaxBookFormat::SALES_VAT_BOOK,
        // "\xB1" alone is not valid UTF-8: without mb_scrub the /u pattern fails and the whole name is lost.
        [['buyer_name' => "Buyer \xB1One\x07", 'taxable_amount' => '1000.00']],
        ['taxable_amount' => '1000.00'],
        reportXmlTextCompany(),
        '2026-06-01',
        '2026-06-30',
    );

    $document = simplexml_load_string($xml);

    expect($document)->not->toBeFalse()
        ->and((string) $document->Header->CompanyName)->toBe('Acme & Sons')
        ->and((string) $document->Rows->Invoice[0]->Buyer_Name)->toStartWith('Buyer ')
        ->and((string) $document->Rows->Invoice[0]->Buyer_Name)->toEndWith('One')
        ->and((string) $document->Rows->Invoice[0]->Taxable_Amount)->toBe('1000.00');
});

test('the register XML scrubs invalid UTF-8, says issued for posted and counts posted rows apart', function () {
    $xml = RegisterXml::render(
        RegisterFormat::SALES_REGISTER,
        [
            ['sn' => 1, 'customer' => "Buyer \xB1One", 'status' => 'posted', 'taxable_amount' => '1000.00'],
            ['sn' => 2, 'customer' => 'Second', 'status' => 'cancelled', 'taxable_amount' => '500.00'],
            ['sn' => 3, 'customer' => 'Third', 'status' => 'draft', 'taxable_amount' => '10.00'],
        ],
        [['node' => 'Totals', 'label' => 'Total', 'values' => ['taxable_amount' => '1000.00']]],
        reportXmlTextCompany(),
        '2026-06-01',
        '2026-06-30',
        null,
        1,
    );

    $document = simplexml_load_string($xml);

    expect($document)->not->toBeFalse()
        ->and((string) $document->Rows->Invoice[0]->Customer_Name)->toStartWith('Buyer ')
        ->and((string) $document->Rows->Invoice[0]->Customer_Name)->toEndWith('One')
        ->and((string) $document->Rows->Invoice[0]->Entry)->toBe('issued')
        ->and((string) $document->Rows->Invoice[1]->Entry)->toBe('cancelled')
        // An unexpected status is passed through, never relabelled as issued.
        ->and((string) $document->Rows->Invoice[2]->Entry)->toBe('draft')
        ->and((string) $document->Totals->Count)->toBe('3')
        ->and((string) $document->Totals->PostedCount)->toBe('1')
        ->and((string) $document->Totals->Taxable_Amount)->toBe('1000.00');
});

test('the register XML omits PostedCount when the caller does not pass one', function () {
    $document = simplexml_load_string(RegisterXml::render(
        RegisterFormat::VAT_REGISTER,
        [['sn' => 1, 'entry' => 'issued', 'vat_amount' => '130.00']],
        [['node' => 'OutputVat', 'label' => 'Output VAT', 'values' => ['vat_amount' => '130.00']]],
        reportXmlTextCompany(),
        '2026-06-01',
        '2026-06-30',
    ));

    expect((string) $document->Totals->Count)->toBe('1')
        ->and(isset($document->Totals->PostedCount))->toBeFalse()
        ->and((string) $document->Rows->Transaction[0]->Entry)->toBe('issued');
});

test('RegisterFormat maps entry values and labels', function () {
    expect(RegisterFormat::entry('posted'))->toBe('issued')
        ->and(RegisterFormat::entry('issued'))->toBe('issued')
        ->and(RegisterFormat::entry('cancelled'))->toBe('cancelled')
        ->and(RegisterFormat::entry(null))->toBeNull()
        ->and(RegisterFormat::entryLabel('posted'))->toBe('Issued')
        ->and(RegisterFormat::entryLabel('cancelled'))->toBe('Cancelled')
        ->and(RegisterFormat::entryLabel('draft'))->toBe('Draft')
        ->and(RegisterFormat::entryLabel(null))->toBe('-');
});
