<?php

use App\Enums\FiscalYearStatus;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\PrintLog;
use App\Models\Sale;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Printing\BrowserPrintPage;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

afterEach(function () {
    tenancy()->end();
});

test('a bill with a Nepali name is printed by the browser, an English one stays a PDF', function () {
    $domain = 'nepali-text-print.tenant-test';
    $tenant = Tenant::create(['company_name' => 'Acme Co']);
    $tenant->domains()->create(['domain' => $domain]);

    [$nepaliId, $englishId, $customerId, $itemId] = $tenant->run(function () {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        $item = Item::factory()->create(['name' => 'Rice', 'is_vatable' => true, 'is_stockable' => false]);
        $post = fn (Customer $customer): int => Sale::post(
            ['customer_id' => $customer->id, 'invoice_type' => 'full', 'date' => '2026-06-01', 'payment_mode' => 'cash'],
            [['item_id' => $item->id, 'quantity' => 2, 'rate' => 100]],
            $owner,
        )->id;
        $nepali = Customer::factory()->create(['name' => 'सीता स्टोर', 'address' => 'Kathmandu']);

        return [$post($nepali), $post(Customer::factory()->create(['name' => 'Ram Traders', 'address' => 'Pokhara'])), $nepali->id, $item->id];
    });

    $this->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);

    $page = $this->get("http://{$domain}/sales/{$nepaliId}/print")->assertOk();

    expect($page->headers->get('Content-Type'))->toStartWith('text/html')
        ->and($page->getContent())->toContain('सीता स्टोर')
        ->and($page->getContent())->toContain('/js/print-bill.js')
        // Still the English bill: only the data is Nepali.
        ->and($page->getContent())->not->toContain('कर बीजक');

    $this->get("http://{$domain}/sales/{$englishId}/print")->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    // Printed by the browser or not, the print is logged once.
    $tenant->run(fn () => expect(PrintLog::count())->toBe(2));

    // The estimate preview has its own Print button, so it never opens the dialog.
    $estimate = $this->postJson("http://{$domain}/sales/estimate", [
        'customer_id' => $customerId, 'invoice_type' => 'full', 'date' => '2026-06-01', 'payment_mode' => 'cash',
        'lines' => [['item_id' => $itemId, 'quantity' => 1, 'rate' => 100]],
    ])->assertOk();

    expect($estimate->headers->get('Content-Type'))->toStartWith('text/html')
        ->and($estimate->getContent())->toContain('सीता स्टोर')
        ->and($estimate->getContent())->not->toContain('print-bill.js');

    // On a receipt roll the page takes the roll's width.
    $tenant->run(fn () => CompanySetting::current()->update(['print_paper_size' => '58mm']));
    expect($this->get("http://{$domain}/sales/{$nepaliId}/print")->assertOk()->getContent())->toContain('width: 58mm');

    $tenant->delete();
});

test('only stored public images are inlined into a browser printed page', function () {
    Storage::fake('public');
    Storage::disk('public')->put('logos/a.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $path = Storage::disk('public')->path('logos/a.png');
    $env = base_path('.env');

    $html = BrowserPrintPage::render("<html><head></head><body>नेपाल <img src=\"{$path}\" alt=\"\"><img src=\"{$env}\" alt=\"\"></body></html>");

    expect($html)->toContain('src="data:image/png;base64,')
        ->and($html)->not->toContain($path)
        ->and($html)->toContain($env)
        ->and(substr_count($html, 'base64,'))->toBe(1);
});

test('output() is always a real PDF file, whatever the text', function () {
    expect(Pdf::loadHTML('<html><body>नेपाल</body></html>')->output())->toStartWith('%PDF');
});
