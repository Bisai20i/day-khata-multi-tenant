<!DOCTYPE html>
<html>
<head>
@php
    // English unless SaleController passes the Nepali translator.
    $tr ??= fn (string $label): string => $label;
    // Final display step for figures and unit names, likewise untouched in English.
    $fig ??= fn (string|int $figure): string => (string) $figure;
    $unitName ??= fn (?string $unit): string => (string) $unit;
@endphp
<meta charset="utf-8">
<title>{{ ($isEstimate ?? false) ? $tr('Estimate') : 'Receipt '.$documentNumber }}</title>
<style>
    {{--
        Lightweight narrow single-column thermal layout - deliberately does
        not extend pdf.layout (that view's letterhead grid + fixed A4/A5
        @page size doesn't fit a 58mm/80mm roll). SaleController::print()
        sets the actual page width via Pdf::setPaper(), so no @page size
        rule is declared here.
    --}}
    * {
        box-sizing: border-box;
    }

    body {
        font-family: Helvetica, Arial, sans-serif;
        font-size: 9px;
        color: #1a1a1a;
        margin: 0;
        padding: 6px 8px;
    }

    .center {
        text-align: center;
    }

    .company-name {
        font-size: 11px;
        font-weight: bold;
    }

    .doc-title {
        margin-top: 2px;
        font-size: 10px;
        font-weight: bold;
        text-transform: uppercase;
        letter-spacing: .5px;
    }

    .meta {
        font-size: 8px;
        color: #333;
        line-height: 1.5;
    }

    .divider {
        border-top: 1px dashed #1a1a1a;
        margin: 6px 0;
    }

    table {
        width: 100%;
        border-collapse: collapse;
    }

    .items-table th,
    .items-table td {
        text-align: left;
        padding: 2px 0;
        font-size: 8.5px;
    }

    .items-table th {
        border-bottom: 1px solid #1a1a1a;
    }

    .text-right {
        text-align: right;
    }

    .totals-table td {
        padding: 2px 0;
        font-size: 9px;
    }

    .totals-table tr.grand-total td {
        border-top: 1px solid #1a1a1a;
        font-weight: bold;
        padding-top: 4px;
    }

    .status-badge {
        font-weight: bold;
        text-transform: uppercase;
        letter-spacing: .5px;
    }

    .copy-stamp {
        margin-top: 2px;
        font-size: 8px;
        font-weight: bold;
        text-transform: uppercase;
        letter-spacing: .5px;
    }

    .words {
        margin-top: 6px;
        font-size: 8px;
        font-style: italic;
    }

    .footer-note {
        margin-top: 10px;
        text-align: center;
        font-size: 8px;
        font-style: italic;
    }
</style>
</head>
<body>
@include('pdf.partials.cancelled-watermark', ['compact' => true])
@php
    use App\Support\Money\Money;
    use App\Support\Money\Quantity;

    $isAbbreviated = $sale->invoice_type === 'abbreviated';
    $isPan = $sale->invoice_type === 'pan';
    $isFullTaxInvoice = ! $isAbbreviated && ! $isPan;

    $total = Money::of($sale->total);
    $tds = Money::of($sale->tds_amount);
    $headerDiscount = Money::of($sale->discount_amount);
    $taxable = Money::of($sale->taxable_amount);
    $nontaxable = Money::of($sale->nontaxable_amount);
    $vat = Money::of($sale->vat_amount);

    // Same as the A4 bill (sale.blade.php): the Discount row is every discount
    // on the document (each line's own plus the header one), and Subtotal is
    // what the lines came to before any of it.
    $lineDiscounts = $sale->lines->reduce(
        fn (Money $carry, $line) => $carry->plus(Money::of($line->discount_amount)),
        Money::zero(),
    );
    $totalDiscount = $headerDiscount->plus($lineDiscounts);
    $subtotal = $taxable->plus($nontaxable)->plus($totalDiscount);

    // Exactly what the ledger booked: credit settles nothing up front, partial
    // uses its stored split, cash and bank settle the amount due (total less
    // any TDS withheld). Nothing here is recomputed from quantities and rates.
    $settlementDue = $total->minus($tds);
    $paidAmount = match ($sale->payment_mode) {
        'credit' => Money::zero(),
        'partial' => Money::of($sale->cash_amount ?? '0')->plus(Money::of($sale->bank_amount ?? '0')),
        default => $settlementDue,
    };
    $dueAmount = $settlementDue->minus($paidAmount);

    $buyerName = $sale->buyer_name ?? $sale->customer->name;
    $buyerPan = $sale->buyer_pan ?? $sale->customer->tpin;

    $printCopyNumber = max(1, (int) ($copyNumber ?? 1));
    // An unposted cart from SaleController::estimate(): same roll, but titled
    // and stamped so it cannot pass for an issued invoice.
    $isEstimate = $isEstimate ?? false;
    $printDateBs = $dateBs ?? \App\Support\NepaliCalendar::formatBs($documentDate);
@endphp
    <div class="center">
        <div class="company-name">{{ $company->company_name }}</div>
        @if($branchPrintDetails['address'])
            <div class="meta">{{ $branchPrintDetails['address'] }}</div>
        @endif
        @if($branchPrintDetails['phone'])
            <div class="meta">{{ $tr('Phone') }}: {{ $branchPrintDetails['phone'] }}</div>
        @endif
        @if($branchPrintDetails['pan'])
            <div class="meta">{{ $tr('PAN/VAT') }}: {{ $branchPrintDetails['pan'] }}</div>
        @endif
        {{-- A thermal roll is still a legal document: a full tax invoice has
             to say so on its face, not just be titled "Receipt". --}}
        <div class="doc-title">
            {{ $tr($isEstimate ? 'Estimate' : ($isAbbreviated ? 'Abbreviated Tax Invoice' : ($isPan ? 'PAN Invoice' : 'Tax Invoice'))) }}
        </div>
        <div class="copy-stamp">
            {{ $isEstimate ? $tr('Not a Tax Invoice') : ($printCopyNumber > 1 ? $tr('Copy of Original').' - '.$fig($printCopyNumber - 1) : $tr('Original')) }}
        </div>
    </div>

    <div class="divider"></div>

    <div class="meta">
        <div>{{ $tr('No') }}: {{ $documentNumber }}</div>
        @if($printDateBs !== '')
            <div>{{ $tr('Date (BS)') }}: {{ $fig($printDateBs) }} ({{ $tr('AD') }} {{ $fig($dateAd ?? $documentDate) }})</div>
        @else
            <div>{{ $tr('Date (AD)') }}: {{ $fig($dateAd ?? $documentDate) }}</div>
        @endif
        @if(! empty($fiscalYearName))
            <div>{{ $tr('Fiscal Year') }}: {{ $fig($fiscalYearName) }}</div>
        @endif
        {{-- Multi-branch companies only (plan 12, BR12); null otherwise. --}}
        @if(! empty($branchName))
            <div>{{ $tr($branchLabel ?? 'Branch') }}: {{ $branchName }}</div>
        @endif
        @unless($isAbbreviated)
            <div>{{ $tr('Customer') }}: {{ $buyerName }}</div>
            @if($buyerPan)
                <div>{{ $tr('Buyer PAN') }}: {{ $buyerPan }}</div>
            @endif
        @endunless
        <div>{{ $tr('Payment') }}: {{ $tr(ucfirst($sale->payment_mode)) }}</div>
        @if($sale->status === 'cancelled')
            <div class="status-badge">{{ $tr('Cancelled') }}</div>
        @endif
    </div>

    <div class="divider"></div>

    <table class="items-table">
        <thead>
            <tr>
                <th>{{ $tr('Item') }}</th>
                <th class="text-right">{{ $tr('Qty') }}</th>
                <th class="text-right">{{ $tr('Rate') }}</th>
                <th class="text-right">{{ $tr('Amt') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($sale->lines as $line)
                <tr>
                    <td>{{ $line->item->name }} <span style="color:#666;">({{ $unitName($line->itemUnit?->name ?? $line->item->unit) }})</span></td>
                    <td class="text-right">{{ $fig(Quantity::of($line->quantity)->formatQuantity()) }}</td>
                    <td class="text-right">{{ $fig(Quantity::of($line->rate)->formatRate()) }}</td>
                    <td class="text-right">{{ $fig(Money::of($line->line_total)->plus(Money::of($line->discount_amount))->format()) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="divider"></div>

    <table class="totals-table">
        <tr>
            <td>{{ $tr('Subtotal') }}</td>
            <td class="text-right">{{ $fig($subtotal->format()) }}</td>
        </tr>
        @if($totalDiscount->isPositive())
            <tr>
                <td>{{ $tr('Discount') }}</td>
                <td class="text-right">-{{ $fig($totalDiscount->format()) }}</td>
            </tr>
        @endif
        {{-- A full tax invoice keeps its VAT breakdown even on thermal paper;
             it used to be dropped entirely, which made the roll unusable as a
             tax invoice. --}}
        @if($isFullTaxInvoice)
            <tr>
                <td>{{ $tr('Taxable') }}</td>
                <td class="text-right">{{ $fig($taxable->format()) }}</td>
            </tr>
            @if($nontaxable->isPositive())
                <tr>
                    <td>{{ $tr('Non-taxable') }}</td>
                    <td class="text-right">{{ $fig($nontaxable->format()) }}</td>
                </tr>
            @endif
            <tr>
                <td>{{ $tr('VAT') }} ({{ $fig(Money::of($sale->vat_rate)->toString()) }}%)</td>
                <td class="text-right">{{ $fig($vat->format()) }}</td>
            </tr>
        @endif
        @php($roundOff = Money::of($sale->round_off ?? '0'))
        @if(! $roundOff->isZero())
            <tr>
                <td>{{ $tr('Round Off') }}</td>
                <td class="text-right">{{ $fig(($roundOff->isPositive() ? '+' : '').$roundOff->format()) }}</td>
            </tr>
        @endif
        <tr class="grand-total">
            <td>{{ $tr('Total') }}</td>
            <td class="text-right">{{ $fig($total->format()) }}</td>
        </tr>
        @if($tds->isPositive())
            <tr>
                <td>{{ $tr('TDS Withheld') }}</td>
                <td class="text-right">-{{ $fig($tds->format()) }}</td>
            </tr>
            <tr class="grand-total">
                <td>{{ $tr('Net Receivable') }}</td>
                <td class="text-right">{{ $fig($settlementDue->format()) }}</td>
            </tr>
        @endif
        <tr>
            <td>{{ $tr('Paid') }}</td>
            <td class="text-right">{{ $fig($paidAmount->format()) }}</td>
        </tr>
        @if($dueAmount->isPositive())
            <tr>
                <td>{{ $tr('Due') }}</td>
                <td class="text-right">{{ $fig($dueAmount->format()) }}</td>
            </tr>
        @endif
    </table>

    @if(! empty($amountInWords))
        <div class="words">{{ $amountInWords }}</div>
    @endif

    @if($company->invoice_footer_note)
        <div class="footer-note">{{ $company->invoice_footer_note }}</div>
    @endif
</body>
</html>
