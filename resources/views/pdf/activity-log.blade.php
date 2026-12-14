@extends('pdf.layout')

@php
    use App\Exports\ActivityLogExport;
@endphp

@section('title', 'Activity Log')

@section('doc-meta-extra')
    @if(!empty($subjectType))
        <div><strong>Subject:</strong> {{ class_basename($subjectType) }}</div>
    @endif
    @if(!empty($from) || !empty($to))
        <div><strong>Period:</strong> {{ $from ?: '...' }} to {{ $to ?: '...' }}</div>
    @endif
@endsection

@section('content')
    @php
        // Long audit payloads would otherwise blow a single row across several pages.
        $clip = fn (string $text): string => mb_strlen($text) > 1500 ? mb_substr($text, 0, 1500).'…' : $text;
    @endphp

    <style>
        /* The layout's @page size wins over ->setPaper() in Dompdf, so landscape is declared here. */
        @page {
            size: A4 landscape;
            margin: 28px 32px;
        }

        .log-table tr {
            page-break-inside: avoid;
        }

        .log-table th,
        .log-table td {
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

    @if($total > $rows->count())
        <div class="cap-note">Showing the newest {{ $rows->count() }} of {{ $total }} entries - use the Excel export for the full log</div>
    @endif

    <table class="items-table log-table" style="table-layout: fixed;">
        <thead>
            <tr>
                <th style="width: 8%;">When</th>
                <th style="width: 8%;">Actor</th>
                <th style="width: 7%;">Action</th>
                <th style="width: 9%;">Subject</th>
                <th style="width: 16%;">Description</th>
                <th style="width: 7%;">IP address</th>
                <th style="width: 6%;">Source</th>
                <th style="width: 19.5%;">Old values</th>
                <th style="width: 19.5%;">New values</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $log)
                <tr>
                    @foreach(ActivityLogExport::columnValues($log) as $cell)
                        <td>{{ $clip($cell) }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="9" class="text-center">No activity recorded for these filters.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
@endsection
