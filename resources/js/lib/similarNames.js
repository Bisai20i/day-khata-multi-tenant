/**
 * "Is there already a chart-of-accounts name like this one?" - a warning-only
 * match for ledger, group and subgroup names. Server validation is unchanged.
 */

// Words that say what kind of thing the name is, not which one.
const COMMON_WORDS = new Set(['account', 'accounts', 'ac', 'acct', 'ledger', 'group', 'subgroup', 'खाता']);

/**
 * Lower-cased words of a name. Combining marks (\p{M}) are kept so that
 * Devanagari vowel signs survive.
 */
function words(name) {
    return String(name ?? '')
        .normalize('NFKC')
        .toLowerCase()
        .replace(/\p{Cf}/gu, '')
        .replace(/\ba\s*[/.]\s*c\b/g, ' ')
        .split(/[^\p{L}\p{M}\p{N}]+/u)
        .filter(Boolean);
}

function parse(name) {
    const all = words(name);
    const core = all.filter((word) => !COMMON_WORDS.has(word));

    return { full: all.join(''), core: core.join(''), phrase: core.join(' ') };
}

/** Edit distance, counting a swap of two neighbouring characters as one. */
function distance(a, b) {
    let beforePrevious = [];
    let previous = Array.from({ length: b.length + 1 }, (_, j) => j);

    for (let i = 1; i <= a.length; i++) {
        const current = [i];
        for (let j = 1; j <= b.length; j++) {
            current[j] = Math.min(previous[j] + 1, current[j - 1] + 1, previous[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
            if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) {
                current[j] = Math.min(current[j], beforePrevious[j - 2] + 1);
            }
        }
        beforePrevious = previous;
        previous = current;
    }

    return previous[b.length];
}

/** 0 = same name, 1 = one contains the other, 2 = likely typo, null = different. */
function score(typed, other) {
    if (typed.full === other.full || (typed.core && typed.core === other.core)) {
        return 0;
    }

    if (!typed.core || !other.core) {
        return null;
    }

    const shorter = Math.min(typed.core.length, other.core.length);
    const minContained = /[^\x00-\x7f]/.test(typed.core) ? 3 : 4;

    if (shorter >= minContained) {
        // The typed name may still be half-written, so it only has to start a
        // word; an existing name has to appear as whole words. A name left as one
        // word only by dropping a common one ("Bank Accounts") is too generic to
        // be looked for inside the typed name.
        const generic = other.core !== other.full && !other.phrase.includes(' ');

        if (` ${other.phrase}`.includes(` ${typed.phrase}`) || (!generic && ` ${typed.phrase} `.includes(` ${other.phrase} `))) {
            return 1;
        }
    }

    const allowed = shorter >= 10 ? 2 : shorter >= 5 ? 1 : 0;
    // "Bank 1" and "Bank 2" are different accounts, not a typo of each other.
    const digits = (value) => value.replace(/\P{N}/gu, '');

    if (allowed === 0 || Math.abs(typed.core.length - other.core.length) > allowed || digits(typed.core) !== digits(other.core)) {
        return null;
    }

    return distance(typed.core, other.core) <= allowed ? 2 : null;
}

/**
 * Flattens the page props into one candidate list, pre-parsed so that typing
 * does not re-normalise the whole chart on every key.
 */
export function chartNameEntries({ groups, subgroups, accounts }) {
    const entry = (type, row, parent = null) => ({
        type,
        id: row.id,
        name: row.name,
        parent,
        parsed: [row.name, row.name_np].filter(Boolean).map(parse),
    });

    return [
        ...(accounts ?? []).map((row) => entry('Ledger', row)),
        ...(groups ?? []).map((row) => entry('Group', row)),
        ...(subgroups ?? []).map((row) => entry('Subgroup', row, row.account_group?.name ?? null)),
    ];
}

/**
 * Entries whose English or Nepali name is the same as or close to `name`,
 * closest first. `exclude` is the record being edited ({ type, id }).
 */
export function findSimilarNames(name, entries, exclude = null) {
    const typed = parse(name);

    if (typed.full.length < 2) {
        return [];
    }

    const matches = [];

    for (const entry of entries) {
        if (exclude && entry.type === exclude.type && entry.id === exclude.id) {
            continue;
        }

        const scores = entry.parsed.map((other) => score(typed, other)).filter((value) => value !== null);

        if (scores.length > 0) {
            matches.push({ ...entry, score: Math.min(...scores) });
        }
    }

    return matches.sort((a, b) => a.score - b.score);
}
