@extends('pdf.layout')

@php
    use App\Support\Money\Money;
    use App\Support\NepaliCalendar;
    use App\Support\Reports\RegisterFormat;

    $columns = $format['columns'];
    $columnCount = count($columns) + ($withBranch ? 1 : 0);
    // Money columns always trail the text columns, so each summary label spans the leading ones.
    $leading = collect($columns)->takeWhile(fn ($c) => $c['type'] !== 'money')->count();
@endphp

@section('title', $format['title'])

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

    {{-- The controller caps the listed rows; $count and the totals always cover the whole register. --}}
    @if($count > count($rows))
        <div class="cap-note">
            Showing the first {{ count($rows) }} of {{ $count }} rows - use the XML or Excel download for the full list.
            The totals below cover the whole register.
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
                            <td>{{ RegisterFormat::entryLabel($value) }}</td>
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
            @foreach($summary as $block)
                <tr style="background: #f0f0f0;">
                    <td colspan="{{ $leading }}" class="text-right"><strong>{{ $block['label'] }}@if($block['node'] === 'Totals') ({{ ($postedCount ?? null) !== null ? $postedCount.' posted of '.$count.' rows listed' : $count.' rows listed' }})@endif</strong></td>
                    @foreach(array_slice($columns, $leading) as $column)
                        <td class="text-right"><strong>{{ isset($block['values'][$column['key']]) ? Money::of($block['values'][$column['key']])->format() : '' }}</strong></td>
                    @endforeach
                    @if($withBranch)
                        <td></td>
                    @endif
                </tr>
            @endforeach
        </tfoot>
    </table>

    <div class="narration">{{ $format['note'] }}</div>
@endsection
