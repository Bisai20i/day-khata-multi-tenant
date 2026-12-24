{{--
    Diagonal CANCELLED stamp for a cancelled sale invoice (IRD 6(ज): a cancelled
    bill stays on record and must read as cancelled on paper), with the cancel
    date and reason underneath. Rendered only for status 'cancelled', never for
    an estimate. A bill that was corrected or cancelled by credit note keeps
    status 'posted' and is deliberately NOT stamped: it is still a live original
    that the credit note offsets.

    Expects $sale. Optional: $compact (true for the 58/80mm till receipt) and
    $showCancelledStamp (false suppresses it: stitched extra copies would stack
    one stamp per copy on every page).
    dompdf only repeats a position:fixed element on every page when it is a
    DIRECT child of <body>, so include this partial straight under <body>,
    never inside a wrapper div.
--}}
@if(($sale->status ?? null) === 'cancelled' && ! ($isEstimate ?? false) && ($showCancelledStamp ?? true))
    @php
        $compact = $compact ?? false;
        $stampReason = trim((string) ($sale->cancel_reason ?? ''));
        $stampReason = mb_strlen($stampReason) > 140 ? mb_substr($stampReason, 0, 137).'...' : $stampReason;
        $stampDate = $sale->cancelled_at?->format('Y-m-d');
    @endphp
    <div style="position: fixed; top: {{ $compact ? '90px' : '38%' }}; left: {{ $compact ? '2%' : '8%' }}; width: {{ $compact ? '96%' : '84%' }}; text-align: center; transform: rotate(-30deg); transform-origin: 50% 50%; color: #a30000; opacity: 0.3; font-family: Arial, Helvetica, sans-serif; font-weight: bold; z-index: 1000;">
        <div style="font-size: {{ $compact ? '30px' : '88px' }}; letter-spacing: {{ $compact ? '2px' : '6px' }}; border: {{ $compact ? '2px' : '4px' }} solid #a30000; padding: {{ $compact ? '2px 0' : '6px 0' }};">{{ isset($tr) ? $tr('CANCELLED') : 'CANCELLED' }}</div>
        @if($stampDate || $stampReason !== '')
            <div style="font-size: {{ $compact ? '8px' : '15px' }}; margin-top: 6px; letter-spacing: 0;">
                @if($stampDate){{ isset($tr) ? $tr('Cancelled on') : 'Cancelled on' }} {{ isset($fig) ? $fig($stampDate) : $stampDate }}@endif
                @if($stampReason !== '') &mdash; {{ $stampReason }}@endif
            </div>
        @endif
    </div>
@endif
