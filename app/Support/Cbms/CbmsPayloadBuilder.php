<?php

namespace App\Support\Cbms;

use App\Models\Sale;
use App\Models\SalesReturn;
use App\Support\Branches\BranchContext;
use App\Support\Money\Money;
use App\Support\NepaliCalendar;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Builds the IRD CBMS request bodies for POST /api/bill and /api/billreturn.
 *
 * The arrays returned here are credentials-independent: `username`,
 * `password` and `seller_pan` are NOT included. The sender adds them from
 * CbmsCredentials at send time:
 *
 *     ['username' => $c->username, 'password' => $c->password(), 'seller_pan' => $c->sellerPan] + $payload
 *
 * which gives IRD's 21 bill fields (22 + 4 for a bill return, counting
 * isrealtime/datetimeClient). Key order is irrelevant to IRD's JSON binder.
 *
 * Amounts are exact decimal STRINGS ("1130.00"), never floats. IRD's
 * ASP.NET Core model types them as double and can reject a quoted string
 * with code 104, so the wire body must carry them as bare JSON numbers.
 * Never json_encode() a payload directly: use toJson(), which writes every
 * amount field (and a digit-only buyer_pan on a bill return) as an unquoted
 * JSON number copied character-for-character from the decimal string. No
 * float is ever created. The plain array (strings) is what gets stored in
 * cbms_invoice_logs.request_payload.
 *
 * Field mapping (both documents unless noted):
 *  - buyer_pan: bill - Sale.buyer_pan, "" when blank (IRD's sample sends ""
 *    for walk-in customers, null can be rejected with 104). billreturn - the
 *    original sale's buyer_pan (unlinked: customer.tpin) or null when blank;
 *    IRD types it decimal? there, so "" fails with HTTP 400 and toJson()
 *    writes a digit-only PAN as a JSON number.
 *  - buyer_name: Sale.buyer_name (return: original sale's, unlinked:
 *    customer.name), "" when blank.
 *  - fiscal_year: BS 'YYYY.NNN' derived from the document date itself
 *    (Shrawan starts the year), e.g. 2081.082.
 *  - invoice_date / credit_note_date: BS 'YYYY.MM.DD' (AD is rejected, 104).
 *  - total_sales: document `total` (includes round_off, the printed total).
 *  - taxable_sales_vat: document `taxable_amount`. The reference computes
 *    max(0, taxable - non_taxable - export) because its taxable figure is the
 *    whole pre-tax subtotal. Ours is already the vatable-only subtotal after
 *    header discount (DocumentCalculator: vatableSubtotal - its share of the
 *    header discount), exempt and export live only in `nontaxable_amount`,
 *    so the netted reference formula reduces to `taxable_amount` exactly.
 *    Applying the formula literally to our columns would subtract exempt
 *    sales twice.
 *  - vat: document `vat_amount`.
 *  - export_sales: Sale::exportAmount() (return: its nontaxable_amount when
 *    the original sale is an export sale, else 0).
 *  - tax_exempted_sales: nontaxable_amount minus export_sales (a PAN bill,
 *    forced non-taxable, lands here whole).
 *  - excisable_amount, excise, taxable_sales_hst, hst, amount_for_esf, esf:
 *    "0.00" (no data model for them).
 *  - isrealtime: true by default; the sender may pass the sync mode.
 *  - datetimeClient: Kathmandu wall clock 'Y-m-d\TH:i:s' (literal T, no
 *    offset - a space separator got HTTP 400 live). It is the moment of the
 *    attempt, so the sender must rebuild/overwrite it per send.
 *  - billreturn only: ref_invoice_number = original Sale.invoice_number
 *    (null when unlinked), credit_note_number = SalesReturn.credit_note_number,
 *    reason_for_return = SalesReturn.reason ("" when blank).
 *
 * Throws InvalidArgumentException when a document date is missing or
 * outside the supported BS calendar range.
 */
class CbmsPayloadBuilder
{
    /**
     * Fields IRD types as numbers. toJson() writes these unquoted.
     */
    public const AMOUNT_FIELDS = [
        'total_sales', 'taxable_sales_vat', 'vat',
        'excisable_amount', 'excise', 'taxable_sales_hst', 'hst', 'amount_for_esf', 'esf',
        'export_sales', 'tax_exempted_sales',
    ];

    /**
     * Anchored with \A and \z, not ^ and $: `$` also matches before a
     * trailing newline, which would let "1130.00\n" be spliced unquoted into
     * the wire body.
     */
    private const JSON_NUMBER_PATTERN = '/\A-?(0|[1-9]\d*)(\.\d+)?\z/';

    /**
     * A PAN written as a JSON number: digits only, no leading zero (a PAN
     * starting with 0 stays a quoted string so the zero is never lost), and
     * at most 18 digits so any 64-bit integer reader on IRD's side holds it.
     * Anchored with \A and \z for the same reason as JSON_NUMBER_PATTERN.
     */
    private const NUMERIC_PAN_PATTERN = '/\A[1-9]\d{0,17}\z/';

    private const TIMEZONE = 'Asia/Kathmandu';

    /**
     * Body for POST /api/bill.
     *
     * @return array<string, string|bool|null>
     */
    public function forSale(Sale $sale, bool $isRealtime = true, ?CarbonInterface $clientTime = null): array
    {
        $date = $this->documentDate($sale->date, 'Sale '.$sale->getKey());

        $total = Money::of($sale->total ?? '0');
        $taxable = Money::of($sale->taxable_amount ?? '0');
        $nontaxable = Money::of($sale->nontaxable_amount ?? '0');
        $export = Money::of($sale->exportAmount());

        return [
            'buyer_pan' => $this->blankToEmpty($sale->buyer_pan),
            'fiscal_year' => $this->fiscalYear($date),
            'buyer_name' => $this->blankToEmpty($sale->buyer_name),
            'invoice_number' => (string) $sale->invoice_number,
            'invoice_date' => $this->bsDate($date),
            ...$this->financialFields($total, $taxable, $sale->vat_amount, $nontaxable, $export, $isRealtime, $clientTime),
        ];
    }

    /**
     * Body for POST /api/billreturn (credit note).
     *
     * @return array<string, string|bool|null>
     */
    public function forSalesReturn(SalesReturn $return, bool $isRealtime = true, ?CarbonInterface $clientTime = null): array
    {
        $date = $this->documentDate($return->date, 'Sales return '.$return->getKey());

        $sale = $return->sale_id !== null
            ? BranchContext::unrestricted(fn (): ?Sale => $return->sale)
            : null;

        if ($sale !== null) {
            $buyerName = $sale->buyer_name;
            $buyerPan = $sale->buyer_pan;
        } else {
            $customer = $return->customer_id !== null
                ? BranchContext::unrestricted(fn () => $return->customer)
                : null;
            $buyerName = $customer?->name;
            $buyerPan = $customer?->tpin;
        }

        $total = Money::of($return->total ?? '0');
        $taxable = Money::of($return->taxable_amount ?? '0');
        $nontaxable = Money::of($return->nontaxable_amount ?? '0');
        $export = ($sale !== null && $sale->is_export) ? $nontaxable : Money::zero();

        $refInvoiceNumber = $sale !== null ? trim((string) $sale->invoice_number) : '';
        $creditNoteDate = $this->bsDate($date);

        return [
            'buyer_pan' => $this->blankToNull($buyerPan),
            'fiscal_year' => $this->fiscalYear($date),
            'buyer_name' => $this->blankToEmpty($buyerName),
            'ref_invoice_number' => $refInvoiceNumber === '' ? null : $refInvoiceNumber,
            'credit_note_number' => (string) $return->credit_note_number,
            'credit_note_date' => $creditNoteDate,
            'reason_for_return' => $this->blankToEmpty($return->reason),
            ...$this->financialFields($total, $taxable, $return->vat_amount, $nontaxable, $export, $isRealtime, $clientTime),
        ];
    }

    /**
     * The wire body: plain JSON except that every amount field, and a
     * digit-only buyer_pan on a bill return, is written as a bare JSON
     * number copied verbatim from its decimal string. Works on the full
     * payload including the credentials the sender merged in.
     *
     * @param  array<string, mixed>  $payload
     * @param  string  $documentType  'bill' or 'billreturn'
     */
    public static function toJson(array $payload, string $documentType): string
    {
        $nonce = bin2hex(random_bytes(8));
        $replacements = [];

        foreach ($payload as $key => $value) {
            if (! is_string($value) || ! self::isNumericField((string) $key, $value, $documentType)) {
                continue;
            }

            $placeholder = 'cbms-number-'.$nonce.'-'.count($replacements);
            $replacements['"'.$placeholder.'"'] = $value;
            $payload[$key] = $placeholder;
        }

        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return strtr($json, $replacements);
    }

    /**
     * BS fiscal year label IRD expects, 'YYYY.NNN' (e.g. 2073.074).
     */
    public function fiscalYear(CarbonInterface $date): string
    {
        $startYear = NepaliCalendar::fiscalYearStartBsYear(Carbon::instance($date));

        return sprintf('%04d.%03d', $startYear, ($startYear + 1) % 1000);
    }

    /**
     * BS date as IRD expects it, 'YYYY.MM.DD'.
     */
    public function bsDate(CarbonInterface $date): string
    {
        $bs = NepaliCalendar::adToBs(Carbon::instance($date));

        return sprintf('%04d.%02d.%02d', $bs['year'], $bs['month'], $bs['day']);
    }

    private static function isNumericField(string $key, string $value, string $documentType): bool
    {
        if (in_array($key, self::AMOUNT_FIELDS, true)) {
            return preg_match(self::JSON_NUMBER_PATTERN, $value) === 1;
        }

        return $key === 'buyer_pan'
            && $documentType === CbmsResult::DOCUMENT_BILL_RETURN
            && preg_match(self::NUMERIC_PAN_PATTERN, $value) === 1;
    }

    /**
     * @return array<string, string|bool>
     */
    private function financialFields(
        Money $total,
        Money $taxable,
        mixed $vatAmount,
        Money $nontaxable,
        Money $export,
        bool $isRealtime,
        ?CarbonInterface $clientTime,
    ): array {
        $zero = Money::zero()->toString();

        return [
            'total_sales' => $total->toString(),
            'taxable_sales_vat' => Money::max(Money::zero(), $taxable)->toString(),
            'vat' => Money::of($vatAmount ?? '0')->toString(),
            'excisable_amount' => $zero,
            'excise' => $zero,
            'taxable_sales_hst' => $zero,
            'hst' => $zero,
            'amount_for_esf' => $zero,
            'esf' => $zero,
            'export_sales' => $export->toString(),
            'tax_exempted_sales' => Money::max(Money::zero(), $nontaxable->minus($export))->toString(),
            'isrealtime' => $isRealtime,
            'datetimeClient' => ($clientTime !== null ? Carbon::instance($clientTime) : Carbon::now())
                ->setTimezone(self::TIMEZONE)
                ->format('Y-m-d\TH:i:s'),
        ];
    }

    private function documentDate(mixed $date, string $label): CarbonInterface
    {
        if ($date instanceof CarbonInterface) {
            return $date;
        }

        if (is_string($date) && trim($date) !== '') {
            return Carbon::parse($date, self::TIMEZONE);
        }

        throw new InvalidArgumentException("{$label} has no date; cannot build a CBMS payload.");
    }

    private function blankToEmpty(mixed $value): string
    {
        return trim((string) $value);
    }

    private function blankToNull(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
