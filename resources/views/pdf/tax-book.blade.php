@extends('pdf.layout')

@php
    use App\Support\Money\Money;
    use App\Support\NepaliCalendar;

    $columns = $format['columns'];
    $columnCount = count($columns) + ($withBranch ? 1 : 0);
    // Money columns always trail the text columns, so the Total label spans the leading ones.
    $leading = collect($columns)->takeWhile(fn ($c) => $c['type'] !== 'money')->count();
@endphp

@section('title', $format['title'])

{{-- Schedule 6 2(क) header: firm name and PAN come from the layout; the period is BS first, AD beside it. --}}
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

        .tax-book {
            table-layout: auto;
            font-size: 8px;
        }

        .tax-book th,
        .tax-book td {
            padding: 3px 4px;
        }

        .cap-note {
            margin-bottom: 8px;
            font-size: 9px;
            font-weight: bold;
            color: #a30000;
        }
    </style>

    {{-- The controller caps the listed rows; $count and the totals always cover the whole book. --}}
    @if($count > count($rows))
        <div class="cap-note">
            Showing the first {{ count($rows) }} of {{ $count }} rows - use the XML or Excel download for the full list.
            The totals below cover all {{ $count }} rows.
        </div>
    @endif

    <table class="items-table tax-book">
        <thead>
            <tr>
                @foreach($columns as $column)
                    <th class="{{ $column['type'] === 'money' ? 'text-right' : '' }}">{{ $column['label'] }}</th>
                @endforeach
                @if($withBranch)
                    <th>Branch</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    @foreach($columns as $column)
                        @php $value = $row[$column['key']] ?? null; @endphp
                        @if($column['type'] === 'money')
                            <td class="text-right">{{ Money::of($value ?? '0')->format() }}</td>
                        @elseif($column['type'] === 'date')
                            <td>
                                {{ $value ? NepaliCalendar::formatBs($value) : '-' }}
                                @if($value)
                                    <span class="date-ad">({{ $value }})</span>
                                @endif
                            </td>
                        @elseif($column['type'] === 'entry')
                            <td>{{ $value === 'cancelled' ? 'Cancelled' : 'Issued' }}</td>
                        @else
                            <td>{{ $value !== null && $value !== '' ? $value : '-' }}</td>
                        @endif
                    @endforeach
                    @if($withBranch)
                        <td>{{ $row['branch'] ?? '-' }}</td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $columnCount }}" class="text-center">No transactions in this period.</td>
                </tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr style="background: #f0f0f0;">
                <td colspan="{{ $leading }}" class="text-right"><strong>Total ({{ $count }} {{ $count === 1 ? 'row' : 'rows' }})</strong></td>
                @foreach(array_slice($columns, $leading) as $column)
                    <td class="text-right"><strong>{{ Money::of($totals[$column['key']] ?? '0')->format() }}</strong></td>
                @endforeach
                @if($withBranch)
                    <td></td>
                @endif
            </tr>
        </tfoot>
    </table>

    <div class="narration">
        One row per document issued in the period, plus a negative row for each document cancelled in it.
        Amounts are in NPR.
    </div>
@endsection
