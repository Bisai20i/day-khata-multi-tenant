@extends('pdf.layout')

@php
    use App\Exports\CorrectedInvoicesExport;
@endphp

@section('title', 'Corrected / Credit-Noted Invoices')

@section('doc-meta-extra')
    @if(!empty($kind))
        <div><strong>Type:</strong> {{ CorrectedInvoicesExport::kindLabel($kind) }}</div>
    @endif
    @if(!empty($from) || !empty($to))
        <div><strong>Credit note date:</strong> {{ $from ?: '...' }} to {{ $to ?: '...' }}</div>
    @endif
@endsection

@section('content')
    @php
        $clip = fn (?string $text): string => mb_strlen((string) $text) > 300 ? mb_substr((string) $text, 0, 300).'…' : (string) $text;
        $columns = $showBranch ? 12 : 11;
    @endphp

    <style>
        /* The layout's @page size wins over ->setPaper() in Dompdf, so landscape is declared here. */
        @page {
            size: A4 landscape;
            margin: 28px 32px;
        }

        .corrected-table tr {
            page-break-inside: avoid;
        }

        .corrected-table th,
        .corrected-table td {
            padding: 3px 4px;
            font-size: 7.5px;
            vertical-align: top;
            word-wrap: break-word;
        }

        .cap-note {
            margin-bottom: 8px;
            font-size: 9px;
            font-weight: bold;
            color: #a30000;
        }
    </style>

    @if($total > count($rows))
        <div class="cap-note">Showing the newest {{ count($rows) }} of {{ $total }} credit notes - use the Excel export for the full list</div>
    @endif

    <table class="items-table corrected-table" style="table-layout: fixed;">
        <thead>
            <tr>
                <th style="width: {{ $showBranch ? '9' : '10' }}%;">Original invoice</th>
                <th style="width: 7%;">Invoice date</th>
                <th style="width: {{ $showBranch ? '9' : '10' }}%;">Buyer</th>
                <th style="width: 7%;" class="text-right">Invoice total</th>
                <th style="width: 7%;">Type</th>
                <th style="width: 9%;">Credit note</th>
                <th style="width: 7%;">Credit note date</th>
                <th style="width: 7%;" class="text-right">Credit note total</th>
                <th style="width: {{ $showBranch ? '11' : '12' }}%;">Reason</th>
                <th style="width: {{ $showBranch ? '9' : '10' }}%;">Done by</th>
                <th style="width: {{ $showBranch ? '12' : '14' }}%;">Replacement invoice</th>
                @if($showBranch)
                    <th style="width: 6%;">Branch</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    <td>{{ $row['original_invoice'] }}</td>
                    <td>{{ $row['original_date'] }}</td>
                    <td>{{ $clip($row['buyer']) }}</td>
                    <td class="text-right">{{ $row['original_total'] }}</td>
                    <td>{{ CorrectedInvoicesExport::kindLabel($row['kind']) }}</td>
                    <td>{{ $row['credit_note_number'] }}</td>
                    <td>{{ $row['credit_note_date'] }}</td>
                    <td class="text-right">{{ $row['credit_note_total'] }}</td>
                    <td>{{ $clip($row['reason']) }}</td>
                    <td>
                        {{ $row['done_by'] ?? '' }}
                        @if(!empty($row['done_at']))
                            <br>{{ $row['done_at'] }}
                        @endif
                    </td>
                    <td>
                        @if(!empty($row['replacement_invoice']))
                            {{ $row['replacement_invoice'] }}
                            <br>{{ $row['replacement_date'] }} - {{ $row['replacement_total'] }}
                        @else
                            -
                        @endif
                    </td>
                    @if($showBranch)
                        <td>{{ $row['branch']['name'] ?? '' }}</td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $columns }}" class="text-center">No corrected or credit-noted invoices for these filters.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
@endsection
