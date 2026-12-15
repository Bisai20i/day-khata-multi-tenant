@extends('pdf.layout')

@section('title', 'User Manual')

{{-- The text comes from App\Support\Help\ManualContent, the same source as the in-app Help page. --}}
@section('doc-meta-extra')
    <div><strong>Revision:</strong> {{ $revision }}</div>
@endsection

@section('content')
    {{-- The layout's @page follows the company's invoice paper size (A5 for some); the manual is always A4 portrait. --}}
    <style>
        @page {
            size: A4 portrait;
        }

        .manual-contents {
            margin-bottom: 14px;
            font-size: 9.5px;
            line-height: 1.6;
        }

        .manual-contents-title {
            font-size: 11px;
            font-weight: bold;
            margin-bottom: 4px;
        }

        .manual-section {
            margin-bottom: 14px;
            page-break-inside: avoid;
        }

        .manual-section-title {
            font-size: 12px;
            font-weight: bold;
            border-bottom: 1px solid #ccc;
            padding-bottom: 3px;
            margin-bottom: 6px;
        }

        .manual-intro {
            font-size: 10px;
            line-height: 1.55;
            margin-bottom: 5px;
        }

        .manual-points {
            margin: 0 0 0 16px;
            padding: 0;
        }

        .manual-points li {
            font-size: 10px;
            line-height: 1.55;
            margin-bottom: 3px;
        }

        .manual-note {
            margin-top: 6px;
            padding: 6px 8px;
            border-left: 3px solid #1a1a1a;
            background: #f4f4f4;
            font-size: 9.5px;
            line-height: 1.5;
        }
    </style>

    <div class="manual-contents">
        <div class="manual-contents-title">Contents</div>
        @foreach($sections as $section)
            <div>{{ $section['title'] }}</div>
        @endforeach
    </div>

    @foreach($sections as $section)
        <div class="manual-section">
            <div class="manual-section-title">{{ $section['title'] }}</div>
            <div class="manual-intro">{{ $section['intro'] }}</div>
            @if(count($section['points']) > 0)
                <ul class="manual-points">
                    @foreach($section['points'] as $point)
                        <li>{{ $point }}</li>
                    @endforeach
                </ul>
            @endif
            @if(!empty($section['note']))
                <div class="manual-note"><strong>Note:</strong> {{ $section['note'] }}</div>
            @endif
        </div>
    @endforeach
@endsection
