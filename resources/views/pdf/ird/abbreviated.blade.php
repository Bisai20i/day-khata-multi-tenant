{{-- ABBREVIATED TAX INVOICE, ported from legacy bills/abit-invoice-print-preview.
     It carries no buyer information and no VAT breakdown. --}}
@php
    use App\Support\Money\Money;

    $panLabel = 'PAN No.';
    $descriptionLabel = 'Description of Goods';
    $bankLabel = 'Bank/Digital';
    $signatureLabel = "(Seller's Signature)";
@endphp
<div class="invoice-page">
    @include('pdf.ird._company')

    <div class="title-bar section">
        <div class="title">{{ $isEstimate ? $tr('ESTIMATE') : $tr('ABBREVIATED TAX INVOICE') }}</div>
        @if($sale->status === 'cancelled')
            <div><span class="cancelled">{{ $tr('Cancelled') }}</span></div>
        @endif
    </div>

    <table class="info-section section">
        <tr>
            <td class="half">
                <table>
                    <tr class="info-row"><td class="info-label">{{ $tr('Invoice Number') }}</td><td class="info-colon">:</td><td>{{ $documentNumber }}</td></tr>
                    <tr class="info-row"><td class="info-label">{{ $tr('Tax Rate') }}</td><td class="info-colon">:</td><td>{{ $fig(Money::of($sale->vat_rate)->toString()) }}%</td></tr>
                </table>
            </td>
            <td class="half">
                <table>
                    <tr class="info-row"><td class="info-label">{{ $tr('Date') }}</td><td class="info-colon">:</td><td>{{ $dateLabel }}</td></tr>
                    @if($printFiscalYearName)
                        <tr class="info-row"><td class="info-label">{{ $tr('Fiscal Year') }}</td><td class="info-colon">:</td><td>{{ $fig($printFiscalYearName) }}</td></tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    {{-- IRD-prescribed boxed PAN digits, one box per digit. --}}
    <table class="pan-section section">
        <tr>
            <td class="pan-label">{!! $tr("Taxpayer's PAN:") !!}</td>
            <td>
                <table class="pan-boxes">
                    <tr>
                        @foreach(str_split(str_pad((string) $branchPrintDetails['pan'], 9, ' ', STR_PAD_LEFT)) as $digit)
                            <td>{{ $digit }}</td>
                        @endforeach
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    @include('pdf.ird._items')

    <table class="footer-wrap">
        <tr>
            @include('pdf.ird._payment')
            <td style="width: 50%; padding: 0; border-left: 1.5px solid #000;">
                <table class="totals">
                    <tr><td>{{ $tr('Discount') }}{{ ($discountPercent ?? null) !== null ? ' ('.$fig(Money::of($discountPercent)->toString()).'%)' : '' }}</td><td>{{ $fig($totalDiscount->format()) }}</td></tr>
                    <tr><td>{{ $tr('Taxable Amount') }}</td><td>{{ $fig($taxable->format()) }}</td></tr>
                    @if(! $roundOff->isZero())
                        <tr><td>{{ $tr('Round Off') }}</td><td>{{ $fig($roundOffLabel) }}</td></tr>
                    @endif
                    <tr class="net"><td>{{ $tr('Grand Total') }}</td><td>{{ $fig($total->format()) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="legal-note section">
        <strong>{{ $tr('Note:') }}</strong> {{ $tr('This invoice shall not be issued for the sale of goods or services where the taxable value exceeds NPR 10,000.') }}
    </div>

    @include('pdf.ird._words')
    @include('pdf.ird._signature')
</div>
