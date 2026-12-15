@extends('pdf.layout')

@section('title', $title)

@section('doc-meta-extra')
    @if(!empty($values['applicant.pan']))
        <div><strong>PAN:</strong> {{ $values['applicant.pan'] }}</div>
    @endif
    @if(!empty($values['software.name']))
        <div>
            <strong>Software:</strong> {{ $values['software.name'] }}
            @if(!empty($values['software.version']))
                v{{ $values['software.version'] }}
            @endif
        </div>
    @endif
@endsection

@section('content')
    <style>
        /* A registration document is not an invoice: no Original/Copy stamp. */
        .copy-stamp {
            display: none;
        }

        .ird-doc {
            font-size: 10px;
            line-height: 1.5;
        }

        .ird-doc h1 {
            font-size: 15px;
            margin: 0 0 8px 0;
        }

        .ird-doc h2 {
            font-size: 12px;
            margin: 14px 0 6px 0;
            border-bottom: 1px solid #ccc;
            padding-bottom: 2px;
        }

        .ird-doc h3 {
            font-size: 11px;
            margin: 10px 0 4px 0;
        }

        .ird-doc p,
        .ird-doc ul,
        .ird-doc ol {
            margin: 0 0 6px 0;
        }

        .ird-doc table {
            margin: 4px 0 10px 0;
        }

        .ird-doc th,
        .ird-doc td {
            border: 1px solid #999;
            padding: 3px 5px;
            text-align: left;
            vertical-align: top;
            word-wrap: break-word;
        }

        .ird-doc th {
            background: #eee;
        }

        .ird-doc tr {
            page-break-inside: avoid;
        }

        .ird-doc code {
            font-family: DejaVu Sans Mono, monospace;
            font-size: 8.5px;
        }

        .ird-doc pre {
            background: #f4f4f4;
            border: 1px solid #ddd;
            padding: 6px;
            white-space: pre-wrap;
            word-wrap: break-word;
        }

        .ird-doc .missing-field {
            color: #b00020;
            font-style: italic;
        }
    </style>

    <div class="ird-doc">
        {!! $html !!}
    </div>
@endsection
