@extends('pdf.layout')

@php
    use App\Support\Money\Money;
    use App\Support\NepaliCalendar;

    $moneyColumns = [
        'nontaxable_amount' => 'Non-Taxable',
        'taxable_amount' => 'Taxable',
        'vat_amount' => 'VAT',
        'round_off' => 'Round Off',
        'total' => 'Total',
    ];
@endphp

@section('title', 'Abbreviated Invoice Day Summary')

@section('doc-meta-extra')
    <div>
        <strong>Period (BS):</strong> {{ NepaliCalendar::formatBs($from) }} to {{ NepaliCalendar::formatBs($to) }}
        <span class="date-ad">(AD {{ $from }} to {{ $to }})</span>
    </div>
    @if(!empty($branchFilterLabel))
        <div>{{ $branchFilterLabel }}</div>
    @endif
@endsection

@section('content')
    {{-- The layout's @page size wins over ->setPaper() in Dompdf, so landscape is declared here. --}}
    <style>
        @page {
            size: A4 landscape;
            margin: 24px 20px;
        }

        .day-summary {
            table-layout: auto;
            font-size: 9px;
        }

        .day-summary th,
        .day-summary td {
            padding: 3px 4px;
        }

        .cap-note {
            margin-bottom: 8px;
            font-size: 9px;
            font-weight: bold;
            color: #a30000;
        }
    </style>

    {{-- The controller caps the listed rows; $count and the totals always cover every row. --}}
    @if($count > count($rows))
        <div class="cap-note">
            Showing the first {{ count($rows) }} of {{ $count }} rows - use the Excel download for the full list.
            The totals below cover all {{ $count }} rows.
        </div>
    @endif

    <table class="items-table day-summary">
        <thead>
            <tr>
                <th>Date</th>
                @if($withBranch)
                    <th>Branch</th>
                @endif
                <th>First Bill #</th>
                <th>Last Bill #</th>
                <th class="text-right">Bills</th>
                <th class="text-right">Cancelled</th>
                @foreach($moneyColumns as $label)
                    <th class="text-right">{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    <td>
                        {{ NepaliCalendar::formatBs($row['date']) }}
                        <span class="date-ad">({{ $row['date'] }})</span>
                    </td>
                    @if($withBranch)
                        <td>{{ $row['branch'] ?? '-' }}</td>
                    @endif
                    <td>{{ $row['first_number'] ?? '-' }}</td>
                    <td>{{ $row['last_number'] ?? '-' }}</td>
                    <td class="text-right">{{ $row['bill_count'] }}</td>
                    <td class="text-right">{{ $row['cancelled_count'] }}</td>
                    @foreach($moneyColumns as $key => $label)
                        <td class="text-right">{{ Money::of($row[$key])->format() }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $withBranch ? 11 : 10 }}" class="text-center">No abbreviated invoices in this period.</td>
                </tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr style="background: #f0f0f0;">
                <td colspan="{{ $withBranch ? 4 : 3 }}" class="text-right"><strong>Total</strong></td>
                <td class="text-right"><strong>{{ $totals['bill_count'] }}</strong></td>
                <td class="text-right"><strong>{{ $totals['cancelled_count'] }}</strong></td>
                @foreach($moneyColumns as $key => $label)
                    <td class="text-right"><strong>{{ Money::of($totals[$key])->format() }}</strong></td>
                @endforeach
            </tr>
        </tfoot>
    </table>

    <div class="narration">
        A bill counts on the day it was issued, and a cancellation comes out as a negative on the day it was cancelled.
        Sales returns and credit notes are not deducted. First and last bill numbers are the lowest and highest issued
        that day, so a range can have gaps. Amounts are in NPR.
    </div>
@endsection
