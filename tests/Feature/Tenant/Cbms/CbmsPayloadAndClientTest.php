<?php

use App\Models\Customer;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Support\Cbms\CbmsCredentials;
use App\Support\Cbms\CbmsPayloadBuilder;
use App\Support\Cbms\CbmsResult;
use App\Support\Cbms\SimulationCbmsClient;
use Carbon\Carbon;

/**
 * CBMS request bodies, the IRD response-code map, the simulation client and
 * the credentials value object. Pure: no tenant, no database rows - the
 * documents are unsaved models, so every figure is exactly what the test
 * wrote. BS dates were checked against App\Support\NepaliCalendar:
 * AD 2026-06-01 = BS 2083-02-18, AD 2026-06-10 = BS 2083-02-27, and 1 Shrawan
 * 2083 = AD 2026-07-17.
 */
function cbmsTPayloadSale(array $attributes = []): Sale
{
    return (new Sale)->forceFill(array_merge([
        'date' => '2026-06-01',
        'invoice_number' => 'S-0001',
        'buyer_name' => ' Ram Traders ',
        'buyer_pan' => '123456789',
        'total' => '1129.99',
        'taxable_amount' => '999.99',
        'nontaxable_amount' => '0.00',
        'vat_amount' => '130.00',
        'is_export' => false,
    ], $attributes));
}

function cbmsTPayloadReturn(?Sale $sale, array $attributes = []): SalesReturn
{
    $return = (new SalesReturn)->forceFill(array_merge([
        'sale_id' => $sale !== null ? 1 : null,
        'date' => '2026-06-10',
        'credit_note_number' => 'CN-7',
        'reason' => '',
        'total' => '565.00',
        'taxable_amount' => '500.00',
        'nontaxable_amount' => '0.00',
        'vat_amount' => '65.00',
    ], $attributes));

    if ($sale !== null) {
        $return->setRelation('sale', $sale);
    }

    return $return;
}

function cbmsTCredentials(string $username = 'Test_CBMS'): CbmsCredentials
{
    return new CbmsCredentials($username, 'test@321', '999999999');
}

test('a bill payload carries exact decimal strings, BS dates and no credentials', function () {
    $payload = (new CbmsPayloadBuilder)->forSale(cbmsTPayloadSale(), true, Carbon::parse('2026-06-10 04:15:30', 'UTC'));

    expect($payload)->toMatchArray([
        'buyer_pan' => '123456789',
        'buyer_name' => 'Ram Traders',
        'fiscal_year' => '2082.083',
        'invoice_number' => 'S-0001',
        'invoice_date' => '2083.02.18',
        'total_sales' => '1129.99',
        'taxable_sales_vat' => '999.99',
        'vat' => '130.00',
        'excisable_amount' => '0.00',
        'excise' => '0.00',
        'taxable_sales_hst' => '0.00',
        'hst' => '0.00',
        'amount_for_esf' => '0.00',
        'esf' => '0.00',
        'export_sales' => '0.00',
        'tax_exempted_sales' => '0.00',
        'isrealtime' => true,
        // Kathmandu wall clock (UTC+5:45) with a literal T and no offset.
        'datetimeClient' => '2026-06-10T10:00:30',
    ])->and($payload)->not->toHaveKey('username')->not->toHaveKey('password')->not->toHaveKey('seller_pan');

    foreach (CbmsPayloadBuilder::AMOUNT_FIELDS as $field) {
        expect($payload[$field])->toBeString();
    }
});

test('the BS fiscal year label rolls over on 1 Shrawan', function () {
    $builder = new CbmsPayloadBuilder;

    expect($builder->forSale(cbmsTPayloadSale(['date' => '2026-07-16']))['fiscal_year'])->toBe('2082.083')
        ->and($builder->forSale(cbmsTPayloadSale(['date' => '2026-07-17']))['fiscal_year'])->toBe('2083.084')
        ->and($builder->forSale(cbmsTPayloadSale(['date' => '2026-07-17']))['invoice_date'])->toMatch('/^2083\.04\.01$/');
});

test('an export bill reports its non-taxable amount as export sales, a PAN bill as exempt sales', function () {
    $builder = new CbmsPayloadBuilder;

    $export = $builder->forSale(cbmsTPayloadSale([
        'is_export' => true, 'total' => '5000.00', 'taxable_amount' => '0.00', 'nontaxable_amount' => '5000.00', 'vat_amount' => '0.00',
    ]));
    $exempt = $builder->forSale(cbmsTPayloadSale([
        'total' => '2500.50', 'taxable_amount' => '0.00', 'nontaxable_amount' => '2500.50', 'vat_amount' => '0.00',
    ]));

    expect($export['export_sales'])->toBe('5000.00')
        ->and($export['tax_exempted_sales'])->toBe('0.00')
        ->and($exempt['export_sales'])->toBe('0.00')
        ->and($exempt['tax_exempted_sales'])->toBe('2500.50');
});

test('a walk-in bill sends empty buyer strings, and the sender can report a non-realtime sync', function () {
    $payload = (new CbmsPayloadBuilder)->forSale(cbmsTPayloadSale(['buyer_pan' => null, 'buyer_name' => '   ']), false);

    expect($payload['buyer_pan'])->toBe('')
        ->and($payload['buyer_name'])->toBe('')
        ->and($payload['isrealtime'])->toBeFalse();
});

test('the wire JSON writes every amount as a bare number copied verbatim, never through a float', function () {
    $payload = (new CbmsPayloadBuilder)->forSale(cbmsTPayloadSale([
        'total' => '12345678901234567.89',
        'taxable_amount' => '12345678901234567.89',
        'vat_amount' => '130.00',
    ]));
    $wire = ['username' => 'Test_CBMS', 'password' => 'secret', 'seller_pan' => '999999999'] + $payload;

    $json = CbmsPayloadBuilder::toJson($wire, CbmsResult::DOCUMENT_BILL);

    // A float would print 1.2345678901234568E+16 and drop the trailing zeros.
    expect($json)->toContain('"total_sales":12345678901234567.89')
        ->and($json)->toContain('"taxable_sales_vat":12345678901234567.89')
        ->and($json)->toContain('"vat":130.00')
        ->and($json)->toContain('"esf":0.00')
        ->and($json)->toContain('"invoice_date":"2083.02.18"')
        ->and($json)->toContain('"fiscal_year":"2082.083"')
        // On /api/bill the buyer PAN stays a string.
        ->and($json)->toContain('"buyer_pan":"123456789"')
        ->and($json)->toContain('"isrealtime":true')
        ->and($json)->not->toContain('cbms-number-')
        ->and(json_decode($json, true, 512, JSON_BIGINT_AS_STRING))->toBeArray();
});

test('a value that is not a clean decimal is never spliced into the JSON unquoted', function () {
    $json = CbmsPayloadBuilder::toJson([
        'vat' => "130.00\n",
        'esf' => '1e5',
        'hst' => '01.00',
        'total_sales' => '-5.50',
        'invoice_number' => '123',
    ], CbmsResult::DOCUMENT_BILL);

    expect($json)->toContain('"vat":"130.00\n"')
        ->and($json)->toContain('"esf":"1e5"')
        ->and($json)->toContain('"hst":"01.00"')
        ->and($json)->toContain('"total_sales":-5.50')
        // Only amount fields are numbers: the invoice number stays a string.
        ->and($json)->toContain('"invoice_number":"123"');
});

test('a bill return payload references the original bill and dates the credit note in BS', function () {
    $sale = cbmsTPayloadSale();
    $payload = (new CbmsPayloadBuilder)->forSalesReturn(cbmsTPayloadReturn($sale));

    expect($payload)->toMatchArray([
        'buyer_pan' => '123456789',
        'buyer_name' => 'Ram Traders',
        'fiscal_year' => '2082.083',
        'ref_invoice_number' => 'S-0001',
        'credit_note_number' => 'CN-7',
        'credit_note_date' => '2083.02.27',
        'reason_for_return' => '',
        'total_sales' => '565.00',
        'taxable_sales_vat' => '500.00',
        'vat' => '65.00',
        'export_sales' => '0.00',
    ]);

    // /api/billreturn types buyer_pan as a number: digit-only PANs go bare.
    expect(CbmsPayloadBuilder::toJson($payload, CbmsResult::DOCUMENT_BILL_RETURN))->toContain('"buyer_pan":123456789');
});

test('a bill return keeps a leading-zero PAN quoted and sends null for a blank one', function () {
    $builder = new CbmsPayloadBuilder;

    $leadingZero = $builder->forSalesReturn(cbmsTPayloadReturn(cbmsTPayloadSale(['buyer_pan' => '012345678'])));
    $blank = $builder->forSalesReturn(cbmsTPayloadReturn(cbmsTPayloadSale(['buyer_pan' => ' '])));

    expect(CbmsPayloadBuilder::toJson($leadingZero, CbmsResult::DOCUMENT_BILL_RETURN))->toContain('"buyer_pan":"012345678"')
        ->and($blank['buyer_pan'])->toBeNull()
        ->and(CbmsPayloadBuilder::toJson($blank, CbmsResult::DOCUMENT_BILL_RETURN))->toContain('"buyer_pan":null');
});

test('a return against an export bill reports its non-taxable amount as export sales', function () {
    $sale = cbmsTPayloadSale(['is_export' => true]);
    $payload = (new CbmsPayloadBuilder)->forSalesReturn(cbmsTPayloadReturn($sale, [
        'total' => '300.00', 'taxable_amount' => '0.00', 'nontaxable_amount' => '300.00', 'vat_amount' => '0.00',
    ]));

    expect($payload['export_sales'])->toBe('300.00')
        ->and($payload['tax_exempted_sales'])->toBe('0.00');
});

test('an unlinked return takes the buyer from the customer and carries no reference', function () {
    $return = cbmsTPayloadReturn(null, ['customer_id' => 5]);
    $return->setRelation('customer', (new Customer)->forceFill(['name' => 'Walk In', 'tpin' => '555555555']));

    $payload = (new CbmsPayloadBuilder)->forSalesReturn($return);

    expect($payload['ref_invoice_number'])->toBeNull()
        ->and($payload['buyer_name'])->toBe('Walk In')
        ->and($payload['buyer_pan'])->toBe('555555555');
});

test('a document without a date cannot be built', function () {
    (new CbmsPayloadBuilder)->forSale(cbmsTPayloadSale(['date' => null]));
})->throws(InvalidArgumentException::class, 'has no date');

test('IRD response codes map to the documented outcomes', function (int $code, string $type, string $outcome, bool $needsReview) {
    $result = CbmsResult::fromCode($code, $type);

    expect($result->code)->toBe($code)
        ->and($result->outcome)->toBe($outcome)
        ->and($result->isSuccess())->toBe($outcome === CbmsResult::OUTCOME_SUCCESS)
        ->and($result->needsReview())->toBe($needsReview)
        // Every IRD answer is final; only a transport failure is retried.
        ->and($result->shouldRetry())->toBeFalse();
})->with([
    'bill 200' => [200, CbmsResult::DOCUMENT_BILL, CbmsResult::OUTCOME_SUCCESS, false],
    'billreturn 200' => [200, CbmsResult::DOCUMENT_BILL_RETURN, CbmsResult::OUTCOME_SUCCESS, false],
    'bill 100 bad credentials' => [100, CbmsResult::DOCUMENT_BILL, CbmsResult::OUTCOME_CREDENTIALS_MISMATCH, false],
    'bill 101 duplicate' => [101, CbmsResult::DOCUMENT_BILL, CbmsResult::OUTCOME_NEEDS_REVIEW, true],
    'billreturn 101 bill missing' => [101, CbmsResult::DOCUMENT_BILL_RETURN, CbmsResult::OUTCOME_NEEDS_REVIEW, true],
    'billreturn 105 bill missing' => [105, CbmsResult::DOCUMENT_BILL_RETURN, CbmsResult::OUTCOME_NEEDS_REVIEW, true],
    'bill 105 is a failure' => [105, CbmsResult::DOCUMENT_BILL, CbmsResult::OUTCOME_FAILED, false],
    'bill 102' => [102, CbmsResult::DOCUMENT_BILL, CbmsResult::OUTCOME_FAILED, false],
    'bill 103' => [103, CbmsResult::DOCUMENT_BILL, CbmsResult::OUTCOME_FAILED, false],
    'bill 104' => [104, CbmsResult::DOCUMENT_BILL, CbmsResult::OUTCOME_FAILED, false],
    'unknown 999' => [999, CbmsResult::DOCUMENT_BILL, CbmsResult::OUTCOME_FAILED, false],
]);

test('an unreachable endpoint is the only retryable outcome', function () {
    $result = CbmsResult::unreachable('timeout', 504);

    expect($result->code)->toBeNull()
        ->and($result->shouldRetry())->toBeTrue()
        ->and($result->isSuccess())->toBeFalse()
        ->and(CbmsResult::failed('<html>')->shouldRetry())->toBeFalse();
});

test('the simulation client answers 200, 101, 105, 104 and 100 deterministically', function () {
    $client = new SimulationCbmsClient;
    $credentials = cbmsTCredentials();

    expect($client->sendReturn(['ref_invoice_number' => 'S-1'], $credentials)->code)->toBe(105)
        ->and($client->send(['invoice_number' => 'S-1'], $credentials)->code)->toBe(200)
        ->and($client->send(['invoice_number' => 'S-1'], $credentials)->code)->toBe(101)
        ->and($client->sendReturn(['ref_invoice_number' => 'S-1'], $credentials)->code)->toBe(200)
        ->and($client->send(['invoice_number' => ''], $credentials)->code)->toBe(104)
        ->and($client->send(['invoice_number' => 'S-2'], cbmsTCredentials(SimulationCbmsClient::WRONG_USERNAME))->code)->toBe(100);
});

test('CBMS credentials never reveal the password when dumped, serialized or encoded', function () {
    $credentials = cbmsTCredentials();

    ob_start();
    var_dump($credentials);
    $dumped = (string) ob_get_clean();

    $renderings = [
        json_encode($credentials),
        serialize($credentials),
        print_r($credentials, true),
        var_export($credentials, true),
        (string) $credentials,
        $dumped,
    ];

    foreach ($renderings as $rendering) {
        expect($rendering)->not->toContain('test@321');
    }

    expect($credentials->password())->toBe('test@321')
        ->and(json_encode($credentials))->toContain('[redacted]');
});
