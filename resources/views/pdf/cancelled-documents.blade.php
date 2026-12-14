@extends('pdf.layout')

@section('title', 'Cancelled Documents')

@section('doc-meta-extra')
    @if(!empty($from) || !empty($to))
        <div>
            <strong>Period (BS):</strong>
            {{ ($fromBs ?? '') !== '' ? $fromBs : ($from ?: '...') }} to {{ ($toBs ?? '') !== '' ? $toBs : ($to ?: '...') }}
        </div>
    @else
        <div><strong>Period:</strong> All dates</div>
    @endif
    @if(!empty($partyLabel))
        <div>{{ $partyLabel }}</div>
    @endif
@endsection

@section('content')
    @php
        $showBranch = (bool) ($showBranch ?? false);
        $columnCount = $showBranch ? 8 : 7;
        // A module document's cancelledAt is a datetime, a standalone voucher's
        // is a plain date; both slice to the calendar day.
        $dateWithBs = function (?string $value): string {
            if ($value === null || $value === '') {
                return '-';
            }

            $day = substr($value, 0, 10);
            $bs = \App\Support\NepaliCalendar::formatBs($day);

            return $bs !== '' ? $bs.' (AD '.$day.')' : $day;
        };
    @endphp

    <style>
        /* The layout's @page size wins over ->setPaper() in Dompdf, so landscape is declared here. */
        @page {
            size: A4 landscape;
            margin: 28px 32px;
        }

        .cancel-table tr {
            page-break-inside: avoid;
        }

        .cancel-table th,
        .cancel-table td {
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
        <div class="cap-note">Showing the newest {{ count($rows) }} of {{ $total }} cancelled documents - use the Excel export for the full list</div>
    @endif

    <table class="items-table cancel-table" style="table-layout: fixed;">
        <thead>
            <tr>
                <th style="width: {{ $showBranch ? '9' : '10' }}%;">Type</th>
                <th style="width: {{ $showBranch ? '10' : '11' }}%;">Number</th>
                @if($showBranch)
                    <th style="width: 9%;">Branch</th>
                @endif
                <th style="width: {{ $showBranch ? '13' : '14' }}%;">Date</th>
                <th style="width: {{ $showBranch ? '13' : '14' }}%;">Cancelled at</th>
                <th style="width: {{ $showBranch ? '11' : '12' }}%;">Cancelled by</th>
                <th style="width: {{ $showBranch ? '21' : '22' }}%;">Reason</th>
                <th style="width: {{ $showBranch ? '14' : '17' }}%;">Party</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    <td>{{ $row['type'] }}</td>
                    <td>{{ $row['number'] }}</td>
                    @if($showBranch)
                        <td>{{ $row['branch']['name'] ?? '-' }}</td>
                    @endif
                    <td>{{ $dateWithBs($row['date'] ?? null) }}</td>
                    <td>{{ $dateWithBs($row['cancelledAt'] ?? null) }}</td>
                    <td>{{ $row['cancelledBy'] ?? '-' }}</td>
                    <td>{{ $row['reason'] ?? '-' }}</td>
                    <td>{{ $row['party'] ?? '-' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $columnCount }}" class="text-center">No cancelled documents for this period or filter.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
@endsection
