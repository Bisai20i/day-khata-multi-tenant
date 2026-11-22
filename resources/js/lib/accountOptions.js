/**
 * Combobox options for a report's account picker.
 *
 * The label is the account name only (codes are hidden on reports). When two
 * accounts share a name, the group name is appended so they can be told apart.
 * `searchValue` still carries the code (and group), so typing a code finds it.
 *
 * @param {Array<{id: number, name: string, code?: string|null, group_name?: string|null}>} accounts
 * @returns {Array<{value: number, label: string, searchValue: string}>}
 */
export function accountPickerOptions(accounts) {
    const nameCounts = new Map();
    accounts.forEach((account) => nameCounts.set(account.name, (nameCounts.get(account.name) ?? 0) + 1));

    return accounts.map((account) => ({
        value: account.id,
        label: nameCounts.get(account.name) > 1 && account.group_name ? `${account.name} · ${account.group_name}` : account.name,
        searchValue: `${account.name} ${account.code ?? ''} ${account.group_name ?? ''}`,
    }));
}
