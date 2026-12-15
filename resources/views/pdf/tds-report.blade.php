@extends('pdf.layout')

@php
    use App\Support\Money\Money;
    use App\Support\NepaliCalendar;
@endphp

@section('title', 'TDS Report')

{{-- The report period (BS first, AD beside it) and the applied filters. --}}
@section('doc-meta-extra')
    <div>
        <strong>Period (BS):</strong> {{ NepaliCalendar::formatBs($from) }} to {{ NepaliCalendar::formatBs($to) }}
        <span class="date-ad">(AD {{ $from }} to {{ $to }})</span>
    </div>
    @if(!empty($storeLabel))
        <div><strong>Store:</strong> {{ $storeLabel }}</div>
    @endif
    @if(!empty($branchFilterLabel))
        <div>{{ $branchFilterLabel }}</div>
    @endif
@endsection

@section('content')
    @php
        $entryLabels = [
            'invoice' => 'Invoice',
            'credit_note' => 'Credit note',
            'debit_note' => 'Debit note',
            'cancelled' => 'Cancelled',
            'credit_note_cancelled' => 'Credit note cancelled',
            'debit_note_cancelled' => 'Debit note cancelled',
        ];

        $sections = [
            ['title' => 'TDS on Sales (claimable credit)', 'partyLabel' => 'Customer', 'documentLabel' => 'Invoice #', 'rows' => $sales, 'total' => $salesTotal, 'totalLabel' => 'Total TDS on Sales'],
            ['title' => 'TDS on Purchases (liability to remit)', 'partyLabel' => 'Supplier', 'documentLabel' => 'Bill #', 'rows' => $purchases, 'total' => $purchasesTotal, 'totalLabel' => 'Total TDS on Purchases'],
        ];
    @endphp
    @foreach($sections as $section)
        @php $columnCount = $withBranch ? 9 : 8; @endphp
        <div style="font-size: 11px; font-weight: bold; margin: 12px 0 6px 0;">{{ $section['title'] }}</div>
        <table class="items-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>{{ $section['documentLabel'] }}</th>
                    <th>{{ $section['partyLabel'] }}</th>
                    @if($withBranch)
                        <th>Branch</th>
                    @endif
                    <th>Entry</th>
                    <th class="text-right">Gross Total</th>
                    <th class="text-right">TDS Rate</th>
                    <th class="text-right">TDS Amount</th>
                    <th>TDS Account</th>
                </tr>
            </thead>
            <tbody>
                @forelse($section['rows'] as $row)
                    <tr>
                        <td>
                            {{ NepaliCalendar::formatBs($row['date']) }}
                            <span class="date-ad">({{ $row['date'] }})</span>
                        </td>
                        <td>{{ $row['document_number'] ?? '-' }}</td>
                        <td>{{ $row['party'] ?? '-' }}</td>
                        @if($withBranch)
                            <td>{{ $row['branch'] ?? '-' }}</td>
                        @endif
                        <td>{{ $entryLabels[$row['entry']] ?? $row['entry'] }}</td>
                        <td class="text-right">{{ Money::of($row['base_total'])->format() }}</td>
                        <td class="text-right">{{ ($row['tds_rate'] ?? null) !== null ? $row['tds_rate'].'%' : '-' }}</td>
                        <td class="text-right">{{ Money::of($row['tds_amount'])->format() }}</td>
                        <td>{{ $row['tds_account'] ?? '-' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $columnCount }}" class="text-center">No transactions in this period.</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr style="background: #f0f0f0;">
                    <td colspan="{{ $columnCount - 2 }}" class="text-right"><strong>{{ $section['totalLabel'] }}</strong></td>
                    <td class="text-right"><strong>{{ Money::of($section['total'])->format() }}</strong></td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    @endforeach

    <table class="totals-table">
        <tr>
            <td>TDS payable (deducted by us, to deposit)</td>
            <td class="text-right"><strong>{{ Money::of($tdsPayable)->format() }}</strong></td>
        </tr>
        <tr>
            <td>TDS receivable (deducted from us, advance tax credit)</td>
            <td class="text-right"><strong>{{ Money::of($tdsReceivable)->format() }}</strong></td>
        </tr>
    </table>
    <div class="clearfix"></div>

    <div class="narration">
        One row per event, in the period the event happened. TDS payable and TDS receivable are not netted:
        TDS deducted by you must be deposited in full, and TDS deducted from you is claimed against your income tax.
    </div>
@endsection
