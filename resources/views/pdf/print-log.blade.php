@extends('pdf.layout')

@section('title', 'Print Log')

@section('doc-meta-extra')
    @if(!empty($from) || !empty($to))
        <div>
            <strong>Period (BS):</strong>
            {{ ($fromBs ?? '') !== '' ? $fromBs : ($from ?: '...') }} to {{ ($toBs ?? '') !== '' ? $toBs : ($to ?: '...') }}
        </div>
    @else
        <div><strong>Period:</strong> All dates</div>
    @endif
    @if(!empty($documentTypeLabel))
        <div><strong>Document type:</strong> {{ $documentTypeLabel }}</div>
    @endif
    @if(!empty($copiesOnly))
        <div>Reprints only</div>
    @endif
    <div><strong>Order:</strong> {{ ($order ?? 'desc') === 'asc' ? 'Oldest first' : 'Newest first' }}</div>
@endsection

@section('content')
    <style>
        .print-log-table tr {
            page-break-inside: avoid;
        }

        .print-log-table th,
        .print-log-table td {
            padding: 3px 4px;
            font-size: 8px;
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
        <div class="cap-note">
            Showing the {{ ($order ?? 'desc') === 'asc' ? 'oldest' : 'newest' }} {{ count($rows) }} of {{ $total }} prints - use the Excel export for the full list
        </div>
    @endif

    <table class="items-table print-log-table" style="table-layout: fixed;">
        <thead>
            <tr>
                <th style="width: 13%;">Printed (BS)</th>
                <th style="width: 15%;">Printed (AD)</th>
                <th style="width: 15%;">Document</th>
                <th style="width: 17%;">Number</th>
                <th style="width: 15%;">Copy</th>
                <th style="width: 17%;">Printed by</th>
                <th style="width: 8%;">Method</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    <td>{{ $row['printed_at_bs'] !== '' ? $row['printed_at_bs'] : '-' }}</td>
                    <td>{{ $row['printed_at_ad'] ?? '-' }}</td>
                    <td>{{ $row['document_type'] }}</td>
                    <td>{{ $row['document_number'] }}</td>
                    <td>{{ \App\Exports\PrintLogExport::copyLabel((int) $row['copy_number']) }}</td>
                    <td>{{ $row['printed_by'] ?? 'System' }}</td>
                    <td>{{ $row['method'] ?? '-' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="text-center">No prints for this period or filter.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
@endsection
