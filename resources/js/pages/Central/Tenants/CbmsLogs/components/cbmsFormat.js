import { formatMoney } from '@/lib/money';

/** Status -> { label, variant } for the shared Badge component. */
export const CBMS_STATUSES = {
    pending: { label: 'Pending', variant: 'neutral' },
    syncing: { label: 'Sending', variant: 'info' },
    sent: { label: 'Sent', variant: 'success' },
    failed: { label: 'Failed', variant: 'danger' },
    needs_review: { label: 'Needs review', variant: 'warning' },
    skipped: { label: 'Skipped', variant: 'neutral' },
};

/** Display order for the status summary chips. */
export const CBMS_STATUS_ORDER = ['needs_review', 'failed', 'pending', 'syncing', 'sent', 'skipped'];

export const CBMS_DOCUMENT_TYPES = {
    bill: 'Invoice',
    billreturn: 'Credit note',
};

export function statusLabel(status) {
    return CBMS_STATUSES[status]?.label ?? String(status ?? '-');
}

export function documentTypeLabel(type) {
    return CBMS_DOCUMENT_TYPES[type] ?? String(type ?? '-');
}

/** Amounts arrive as decimal strings; never pass them through float math. */
export function displayAmount(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    try {
        return formatMoney(value);
    } catch {
        return String(value);
    }
}

export function displayText(value) {
    return value === null || value === undefined || value === '' ? '-' : String(value);
}
