@extends('pdf.layout')

@php
    use App\Exports\Schedule5Export;
    use App\Support\Money\Money;
    use App\Support\NepaliCalendar;

    // pdf.layout reads these for its header block. The controller supplies
    // report/filters/company/generatedAt only, so default the rest here.
    $documentNumber = $documentNumber ?? 'Schedule 5 - Master Bill Report';
    $documentDate = $documentDate ?? \Illuminate\Support\Carbon::today()->toDateString();
    $dateAd = $dateAd ?? $documentDate;
    $dateBs = $dateBs ?? NepaliCalendar::formatBs($documentDate);

    $rows = $report['rows'] ?? [];
    $totals = $report['totals'] ?? [];
    // The controller caps the listed rows; $rowCount is the full filtered count.
    $rowCount = $rowCount ?? count($rows);
@endphp

@section('title', 'IRD Schedule 5 - Master Bills')

@section('doc-meta-extra')
    @foreach(Schedule5Export::filterSummary($filters ?? ($report['filters'] ?? [])) as $line)
        <div>{{ $line }}</div>
    @endforeach
    @if(!empty($generatedAt))
        <div><strong>Generated:</strong> {{ $generatedAt }}</div>
    @endif
@endsection

@section('content')
    @php
        $money = fn (mixed $value): string => Money::of($value ?? '0')->format();
        $totalColumns = [
            'count' => 'Bills',
            'amount' => 'Amount',
            'discount' => 'Discount',
            'taxable_amount' => 'Taxable',
            'non_taxable_amount' => 'Non-Taxable',
            'export_amount' => 'Export',
            'tax_amount' => 'Tax',
            'total_amount' => 'Total',
            'vat_refund_amount' => 'VAT Refund',
        ];
        $totalRows = [
            'Invoices (active only)' => $totals['invoices'] ?? [],
            'Credit notes (active only)' => $totals['credit_notes'] ?? [],
        ];
    @endphp

    <style>
        /* The layout's @page size wins over ->setPaper() in Dompdf, so landscape is declared here. */
        @page {
            size: A4 landscape;
            margin: 24px 20px;
        }

        .s5-table {
            table-layout: fixed;
        }

        .s5-table th,
        .s5-table td {
            padding: 2px 2px;
            font-size: 6.5px;
            vertical-align: top;
            word-wrap: break-word;
        }

        .s5-table th {
            font-size: 6px;
        }

        .s5-table tr {
            page-break-inside: avoid;
        }

        .s5-table td.nowrap {
            white-space: nowrap;
        }

        .s5-table tr.inactive td {
            color: #888;
        }

        .s5-table .strike {
            text-decoration: line-through;
        }

        .s5-inactive-flag {
            color: #a30000;
            font-weight: bold;
            text-transform: uppercase;
        }

        .s5-tag {
            color: #555;
            font-style: italic;
        }

        .s5-totals {
            margin-top: 12px;
            page-break-inside: avoid;
        }

        .s5-totals th,
        .s5-totals td {
            padding: 4px 6px;
            font-size: 8.5px;
        }

        .cap-note {
            margin-bottom: 8px;
            font-size: 9px;
            font-weight: bold;
            color: #a30000;
        }
    </style>

    @if($rowCount > count($rows))
        <div class="cap-note">
            Showing the first {{ count($rows) }} of {{ $rowCount }} bills - use the Excel or XML download for the full list.
            The totals below cover all {{ $rowCount }} bills.
        </div>
    @endif

    <table class="items-table s5-table">
        <thead>
            <tr>
                <th style="width: 4.5%;">Fiscal Year</th>
                <th style="width: 7%;">Bill No</th>
                <th style="width: 8%;">Customer Name</th>
                <th style="width: 5%;">Customer PAN</th>
                <th style="width: 5.5%;">Bill Date (BS)</th>
                <th style="width: 6%;" class="text-right">Amount</th>
                <th style="width: 5%;" class="text-right">Discount</th>
                <th style="width: 6%;" class="text-right">Taxable Amount</th>
                <th style="width: 5.5%;" class="text-right">Tax Amount</th>
                <th style="width: 6.5%;" class="text-right">Total Amount</th>
                <th style="width: 5%;" class="text-right">VAT Refund</th>
                <th style="width: 3%;">Sync with IRD</th>
                <th style="width: 3%;">Is Bill Printed</th>
                <th style="width: 5%;">Is Bill Active</th>
                <th style="width: 5.5%;">Printed Time</th>
                <th style="width: 4.5%;">Entered By</th>
                <th style="width: 4.5%;">Printed By</th>
                <th style="width: 3%;">Is Real-time</th>
                <th style="width: 3.5%;">Payment Method</th>
                <th style="width: 4%;">Transaction ID</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                @php
                    $inactive = ($row['is_bill_active'] ?? true) === false;
                    $strike = $inactive ? 'strike' : '';
                    $isCreditNote = ($row['document_type'] ?? null) === 'credit_note';
                @endphp
                <tr class="{{ $inactive ? 'inactive' : '' }}">
                    <td class="{{ $strike }}">{{ $row['fiscal_year_bs'] ?? '' }}</td>
                    <td class="{{ $strike }}">
                        {{ $row['bill_no'] ?? '' }}
                        @if($isCreditNote)
                            <br><span class="s5-tag">{{ !empty($row['ref_bill_no']) ? 'Credit note of '.$row['ref_bill_no'] : 'Credit note' }}</span>
                        @endif
                    </td>
                    <td class="{{ $strike }}">{{ $row['customer_name'] ?? '' }}</td>
                    <td class="{{ $strike }}">{{ $row['customer_pan'] ?? '' }}</td>
                    <td class="{{ $strike }}">
                        {{ $row['bill_date_bs'] ?? '' }}
                        <br><span class="date-ad">{{ $row['bill_date'] ?? '' }}</span>
                    </td>
                    <td class="text-right nowrap {{ $strike }}">{{ $money($row['amount'] ?? null) }}</td>
                    <td class="text-right nowrap {{ $strike }}">{{ $money($row['discount'] ?? null) }}</td>
                    <td class="text-right nowrap {{ $strike }}">{{ $money($row['taxable_amount'] ?? null) }}</td>
                    <td class="text-right nowrap {{ $strike }}">{{ $money($row['tax_amount'] ?? null) }}</td>
                    <td class="text-right nowrap {{ $strike }}">{{ $money($row['total_amount'] ?? null) }}</td>
                    <td class="text-right nowrap {{ $strike }}">{{ $money($row['vat_refund_amount'] ?? null) }}</td>
                    <td>{{ Schedule5Export::yesNo($row['sync_with_ird'] ?? null) }}</td>
                    <td>{{ Schedule5Export::yesNo($row['is_bill_printed'] ?? null) }}</td>
                    <td>
                        @if($inactive)
                            <span class="s5-inactive-flag">Inactive</span>
                            @if(!empty($row['inactive_reason']))
                                <br>{{ Schedule5Export::inactiveReasonLabel($row['inactive_reason']) }}
                            @endif
                        @else
                            {{ Schedule5Export::yesNo($row['is_bill_active'] ?? null) }}
                        @endif
                    </td>
                    <td>{{ Schedule5Export::timestamp($row['printed_time'] ?? null) }}</td>
                    <td>{{ $row['entered_by_name'] ?? '' }}</td>
                    <td>{{ $row['printed_by_name'] ?? '' }}</td>
                    <td>{{ Schedule5Export::yesNo($row['is_realtime'] ?? null) }}</td>
                    <td>{{ $row['payment_method'] ?? '' }}</td>
                    <td>{{ $row['transaction_id'] ?? '' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="20" class="text-center">No master bills for these filters.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <table class="items-table s5-totals">
        <thead>
            <tr>
                <th>Totals</th>
                @foreach($totalColumns as $label)
                    <th class="text-right">{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($totalRows as $label => $set)
                <tr>
                    <td><strong>{{ $label }}</strong></td>
                    @foreach($totalColumns as $key => $columnLabel)
                        <td class="text-right nowrap">{{ $key === 'count' ? (int) ($set['count'] ?? 0) : $money($set[$key] ?? null) }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="narration">
        Totals cover active bills only. {{ (int) ($totals['inactive_count'] ?? 0) }} inactive (cancelled or credit-noted)
        {{ (int) ($totals['inactive_count'] ?? 0) === 1 ? 'bill is' : 'bills are' }} listed above but excluded from the totals.
    </div>
@endsection
