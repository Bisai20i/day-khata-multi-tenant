{{-- Full TAX INVOICE, ported from legacy bills/full-tax-invoice-print-preview. --}}
@php
    use App\Support\Money\Money;

    $panLabel = 'Tax Registration No. (PAN/VAT)';
    $descriptionLabel = 'Description of Goods/Services';
    $bankLabel = 'Bank/Digital';
    $signatureLabel = '(Authorized Signature)';
@endphp
<div class="invoice-page">
    @include('pdf.ird._company')

    <div class="title-bar section">
        <div class="title">{{ $isEstimate ? $tr('ESTIMATE') : $tr('TAX INVOICE') }}</div>
        <div><span class="pan-note">{{ $tr('VAT Registered Persons Only') }}</span></div>
        @if($sale->status === 'cancelled')
            <div><span class="cancelled">{{ $tr('Cancelled') }}</span></div>
        @endif
    </div>

    <table class="info-section section">
        <tr>
            <td class="half">
                <div class="section-title">{{ $tr('Buyer Details') }}</div>
                <table>
                    <tr class="info-row"><td class="info-label">{{ $tr('Name') }}</td><td class="info-colon">:</td><td>{{ $buyerName }}</td></tr>
                    <tr class="info-row"><td class="info-label">{{ $tr('Address') }}</td><td class="info-colon">:</td><td>{{ $buyerAddress }}</td></tr>
                    <tr class="info-row"><td class="info-label">{{ $tr('Tax Reg. No. (PAN/VAT)') }}</td><td class="info-colon">:</td><td>{{ $buyerPan }}</td></tr>
                </table>
            </td>
            <td class="half">
                <div class="section-title">{{ $tr('Invoice Details') }}</div>
                <table>
                    <tr class="info-row"><td class="info-label">{{ $tr('Invoice Number') }}</td><td class="info-colon">:</td><td>{{ $documentNumber }}</td></tr>
                    <tr class="info-row"><td class="info-label">{{ $tr('Transaction Date') }}</td><td class="info-colon">:</td><td>{{ $dateLabel }}</td></tr>
                    <tr class="info-row"><td class="info-label">{{ $tr('Invoice Issue Date') }}</td><td class="info-colon">:</td><td>{{ $dateLabel }}</td></tr>
                    @if($printFiscalYearName)
                        <tr class="info-row"><td class="info-label">{{ $tr('Fiscal Year') }}</td><td class="info-colon">:</td><td>{{ $fig($printFiscalYearName) }}</td></tr>
                    @endif
                    @if($sale->chalani_number)
                        <tr class="info-row"><td class="info-label">{{ $tr('Chalani No.') }}</td><td class="info-colon">:</td><td>{{ $sale->chalani_number }}</td></tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    @include('pdf.ird._items')

    <table class="footer-wrap">
        <tr>
            @include('pdf.ird._payment')
            <td style="width: 50%; padding: 0;">
                <table class="totals">
                    <tr><td>{{ $tr('Sub Total') }}</td><td>{{ $fig($grossSubtotal->format()) }}</td></tr>
                    <tr><td>{{ $tr('Discount') }}{{ $discountPercent !== null ? ' ('.$fig($discountPercent).'%)' : '' }}</td><td>{{ $fig($totalDiscount->format()) }}</td></tr>
                    <tr><td>{{ $tr('Taxable Amount') }}</td><td>{{ $fig($taxable->format()) }}</td></tr>
                    @if($nontaxable->isPositive())
                        <tr><td>{{ $tr('Non Taxable Amount') }}</td><td>{{ $fig($nontaxable->format()) }}</td></tr>
                    @endif
                    <tr><td>{{ $tr('VAT') }} ({{ $fig(Money::of($sale->vat_rate)->toString()) }}%)</td><td>{{ $fig($vat->format()) }}</td></tr>
                    @if(! $roundOff->isZero())
                        <tr><td>{{ $tr('Round Off') }}</td><td>{{ $fig($roundOffLabel) }}</td></tr>
                    @endif
                    <tr class="net"><td>{{ $tr('Grand Total') }}</td><td>{{ $fig($total->format()) }}</td></tr>
                    {{-- No digital payment rebate row: the stored sale and its
                         voucher carry no rebate, so the bill must not print one. --}}
                    @if($tds->isPositive())
                        <tr><td>{{ $tr('TDS Withheld') }}</td><td>-{{ $fig($tds->format()) }}</td></tr>
                        <tr class="net"><td>{{ $tr('Net Receivable') }}</td><td>{{ $fig($netPayable->format()) }}</td></tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    @if($isExportSale)
        <div style="font-size: 9px; margin-top: 4px;"><strong>{{ $tr('Export sale - zero-rated (0% VAT)') }}</strong></div>
    @endif

    @include('pdf.ird._words')
    @include('pdf.ird._signature')
</div>
