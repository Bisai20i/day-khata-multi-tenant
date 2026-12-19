<table class="sign-section section">
    <tr><td><div class="sign-line">{{ $tr($signatureLabel) }}</div></td></tr>
</table>
<div class="footer-note">
    <p>{{ $tr('(Computer generated invoice does not need signature)') }}</p>
    @if($company->invoice_footer_note)
        <p>{{ $company->invoice_footer_note }}</p>
    @endif
</div>
