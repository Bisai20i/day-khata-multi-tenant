@extends('pdf.layout')

@php
    use App\Support\Money\Money;
    use App\Support\Money\Quantity;
    use App\Support\NepaliCalendar;

    $isPurchase = $ledger === 'purchase-ledger';
    // Date, S.N., bill number(s), [Branch], name, Item, Qty, Rate.
    $leading = 7 + ($isPurchase ? 1 : 0) + ($withBranch ? 1 : 0);
    // ... followed by VAT, Discount and Total.
    $columnCount = $leading + 3;
@endphp

@section('title', $title)

@section('doc-meta-extra')
    <div>
        <strong>Period (BS):</strong> {{ NepaliCalendar::formatBs($from) }} to {{ NepaliCalendar::formatBs($to) }}
        <span class="date-ad">(AD {{ $from }} to {{ $to }})</span>
    </div>
    @if(!empty($branchFilterLabel))
        <div>{{ $branchFilterLabel }}</div>
    @endif
    @foreach($filterLabels as $label)
        <div>{{ $label }}</div>
    @endforeach
@endsection

@section('content')
    {{-- The layout's @page size wins over ->setPaper() in Dompdf, so landscape is declared here. --}}
    <style>
        @page {
            size: A4 landscape;
            margin: 24px 20px;
        }

        .bill-ledger {
            table-layout: auto;
            font-size: 8px;
            border-bottom: 1px solid #ccc;
        }

        .bill-ledger th,
        .bill-ledger td {
            padding: 3px 4px;
        }

        /* Lines of one bill share a block: horizontal rules only between bills. */
        .bill-ledger td {
            border-top: 0;
            border-bottom: 0;
            vertical-align: top;
        }

        .bill-ledger tr.bill-start td {
            border-top: 1px solid #888;
        }

        .cap-note {
            margin-bottom: 8px;
            font-size: 9px;
            font-weight: bold;
            color: #a30000;
        }
    </style>

    {{-- The controller may cap the listed bills; $count and the totals always cover the whole period. --}}
    @if($count > count($bills))
        <div class="cap-note">
            Showing the first {{ count($bills) }} of {{ $count }} bills - use the Excel or CSV download for the full list.
            The totals below cover the full period.
        </div>
    @endif

    <table class="items-table bill-ledger">
        <thead>
            <tr>
                <th>Date (BS)</th>
                <th>S.N.</th>
                @if($isPurchase)
                    <th>Voucher No</th>
                    <th>Party Invoice No</th>
                @else
                    <th>Bill No</th>
                @endif
                @if($withBranch)
                    <th>Branch</th>
                @endif
                <th>{{ $isPurchase ? "Supplier's Name" : "Buyer's Name" }}</th>
                <th>Item</th>
                <th class="text-right">Qty</th>
                <th class="text-right">Rate</th>
                <th class="text-right">VAT</th>
                <th class="text-right">Discount</th>
                <th class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
            @forelse($bills as $bill)
                @foreach($bill['lines'] ?: [null] as $line)
                    <tr class="{{ $loop->first ? 'bill-start' : '' }}">
                        <td>{{ $loop->first ? NepaliCalendar::formatBs($bill['date']) : '' }}</td>
                        <td>{{ $loop->first ? $bill['sn'] : '' }}</td>
                        @if($isPurchase)
                            <td>{{ $loop->first ? ($bill['voucher_number'] ?? '-') : '' }}</td>
                        @endif
                        <td>{{ $loop->first ? ($bill['bill_number'] ?? '-') : '' }}</td>
                        @if($withBranch)
                            <td>{{ $loop->first ? ($bill['branch'] ?? '-') : '' }}</td>
                        @endif
                        <td>{{ $loop->first ? ($bill['party'] ?? '-') : '' }}</td>
                        @if($line === null)
                            <td>-</td>
                            <td class="text-right">-</td>
                            <td class="text-right">-</td>
                            <td class="text-right">-</td>
                            <td class="text-right">-</td>
                            <td class="text-right">-</td>
                        @else
                            @php $bonus = Quantity::of($line['bonus_quantity']); @endphp
                            <td>{{ $line['item'] ?? '-' }}</td>
                            <td class="text-right">{{ trim(Quantity::of($line['quantity'])->formatQuantity().' '.($line['unit'] ?? '')) }}@unless($bonus->isZero()) + {{ $bonus->formatQuantity() }} free @endunless</td>
                            <td class="text-right">{{ Quantity::of($line['rate'])->formatRate() }}</td>
                            <td class="text-right">{{ $line['vatable'] ? Money::of($line['vat_amount'])->format() : '-' }}</td>
                            <td class="text-right">{{ Money::of($line['discount_amount'])->format() }}</td>
                            <td class="text-right">{{ Money::of($line['total'])->format() }}</td>
                        @endif
                    </tr>
                @endforeach
            @empty
                <tr class="bill-start">
                    <td colspan="{{ $columnCount }}" class="text-center">No bills in this period.</td>
                </tr>
            @endforelse
        </tbody>
        {{-- A second tbody, not a tfoot: Dompdf repeats a tfoot on every page. --}}
        <tbody>
            <tr class="bill-start" style="background: #f0f0f0;">
                <td colspan="{{ $leading }}" class="text-right"><strong>Total ({{ $count }} bills)</strong></td>
                <td class="text-right"><strong>{{ Money::of($totals['vat_amount'])->format() }}</strong></td>
                <td class="text-right"><strong>{{ Money::of($totals['discount_amount'])->format() }}</strong></td>
                <td class="text-right"><strong>{{ Money::of($totals['items_total'])->format() }}</strong></td>
            </tr>
            <tr class="bill-start">
                <td colspan="{{ $columnCount - 1 }}" class="text-right">Round Off</td>
                <td class="text-right">{{ Money::of($totals['round_off'])->format() }}</td>
            </tr>
            <tr class="bill-start" style="background: #f0f0f0;">
                <td colspan="{{ $columnCount - 1 }}" class="text-right"><strong>Grand Total</strong></td>
                <td class="text-right"><strong>{{ Money::of($totals['total'])->format() }}</strong></td>
            </tr>
        </tbody>
    </table>

    <div class="narration">Cancelled bills and returns are not included.</div>
@endsection
