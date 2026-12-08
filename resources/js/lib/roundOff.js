import { compareMoney, formatMoney, parseMoney, subtractMoney } from '@/lib/money';

/**
 * The steps a tenant can round bills to (Settings > Round off). Mirrors
 * CompanySetting::ROUND_OFF_PRECISIONS. 0.01 is deliberately absent: every
 * amount already has 2 decimals, so it could only ever suggest 0.00.
 */
export const ROUND_OFF_PRECISIONS = ['10', '1', '0.5', '0.1', '0.05'];

/** A canonical 2dp money string as whole paisa. */
function toPaisa(text) {
    const negative = text[0] === '-';
    const [whole, fraction] = (negative ? text.slice(1) : text).split('.');
    const value = BigInt(whole + fraction);

    return negative ? -value : value;
}

/** Whole paisa back to a canonical 2dp money string. */
function fromPaisa(paisa) {
    const negative = paisa < 0n;
    const digits = (negative ? -paisa : paisa).toString().padStart(3, '0');

    return (negative ? '-' : '') + digits.slice(0, -2) + '.' + digits.slice(-2);
}

/**
 * The signed Round Off that takes `total` (the bill before any Round Off) to
 * its nearest multiple of `precision`, ties rounding up: 1,234.30 at step 1
 * gives -0.30, 1,234.50 gives +0.50, and 1,234.30 at step 0.5 gives +0.20.
 *
 * Exact BigInt arithmetic on paisa, never a float, like the rest of money.js.
 *
 * @param {string|number} total the bill total before Round Off
 * @param {string|number} precision one of ROUND_OFF_PRECISIONS
 * @returns {string|null} a signed 2dp string, or null when there is nothing to
 *   suggest (already on the step, unreadable input, or rounding would take the
 *   bill to zero)
 */
export function suggestRoundOff(total, precision) {
    const parsedTotal = parseMoney(total);
    const parsedStep = parseMoney(precision);

    if (!parsedTotal.ok || !parsedStep.ok) {
        return null;
    }

    const totalPaisa = toPaisa(parsedTotal.value);
    const step = toPaisa(parsedStep.value);

    if (step <= 0n || totalPaisa <= 0n) {
        return null;
    }

    const rounded = ((totalPaisa + step / 2n) / step) * step;

    if (rounded <= 0n || rounded === totalPaisa) {
        return null;
    }

    return fromPaisa(rounded - totalPaisa);
}

const DEVANAGARI_DIGITS = '०१२३४५६७८९';
const ASCII_DIGITS = '0123456789';

/**
 * The largest Round Off, up or down, the server accepts. Mirrors
 * CompanySetting::ROUND_OFF_LIMIT (app/Models/CompanySetting.php): change both
 * together.
 */
export const ROUND_OFF_LIMIT = '99999.99';

/**
 * Cleans what was typed in the Round Off box into something both the money
 * module and the server's `numeric` rule accept, without changing its value:
 * Devanagari digits become ASCII, blank, whitespace and a half-typed "-", "+",
 * "." or "-." all mean "no Round Off" (''), and ".5" / "5." become "0.5" / "5". Anything else comes back
 * trimmed and untouched, so genuinely bad input (letters, "1,5") still gets
 * the calculator's own error. String handling only, never a float.
 *
 * @param {string|number|null|undefined} value the form's current Round Off field
 * @returns {string|number}
 */
export function normalizeRoundOff(value) {
    if (value === null || value === undefined) {
        return '';
    }

    if (typeof value !== 'string') {
        return value;
    }

    // Devanagari digits (०-९) are read as their ASCII twins first, so a Nepali
    // keyboard gets the same value instead of "not a valid number" from the
    // money module and the server. A plain character map, never Number().
    const text = value.replace(/[०-९]/g, (digit) => ASCII_DIGITS[DEVANAGARI_DIGITS.indexOf(digit)]).trim();

    if (/^[+-]?\.?$/.test(text)) {
        return '';
    }

    const bareDecimal = /^([+-]?)(\d*)\.(\d*)$/.exec(text);

    if (bareDecimal) {
        const [, sign, whole, rawFraction] = bareDecimal;
        // "1.500" is the same 2dp amount as "1.50" but trips the server's
        // decimal:0,2 rule, which counts literal digits.
        const fraction = rawFraction.length > 2 ? rawFraction.replace(/0+$/, '').padEnd(2, '0').replace(/^00$/, '') : rawFraction;

        return sign + (whole === '' ? '0' : whole) + (fraction === '' ? '' : '.' + fraction);
    }

    return text;
}

/**
 * The message to show when the typed Round Off is outside +-`limit`, else null.
 * Unreadable or blank input is null too: the calculator and the server report
 * those themselves. Exact comparison on the money module, never a float.
 *
 * @param {string|number|null|undefined} value the form's current Round Off field
 * @param {string} limit a 2dp magnitude, defaults to ROUND_OFF_LIMIT
 * @returns {string|null}
 */
export function roundOffLimitError(value, limit = ROUND_OFF_LIMIT) {
    const cleaned = normalizeRoundOff(value);
    const entered = parseMoney(cleaned === '' ? '0' : cleaned);

    if (!entered.ok) {
        return null;
    }

    const lower = '-' + limit;

    if (compareMoney(entered.value, limit) <= 0 && compareMoney(entered.value, lower) >= 0) {
        return null;
    }

    return `Round off must be between ${formatMoney(lower)} and ${formatMoney(limit)}`;
}

/**
 * The bill total with the typed Round Off taken back out, which is what the
 * suggestion has to round. Null while the Round Off field holds something the
 * calculator would reject.
 *
 * @param {string} totalWithRoundOff `totals.total` from calculateDocument
 * @param {string|number|null} roundOff the form's current Round Off field
 * @returns {string|null}
 */
export function totalBeforeRoundOff(totalWithRoundOff, roundOff) {
    const cleaned = normalizeRoundOff(roundOff);
    const entered = parseMoney(cleaned === '' ? '0' : cleaned);

    return entered.ok ? subtractMoney(totalWithRoundOff, entered.value) : null;
}
