<script setup>
import { computed } from 'vue';

/**
 * Field-level view of one activity log row. Updated rows render as
 * Field | Old value | New value (changed keys only); created / deleted rows
 * render the stored snapshot. Values are shown exactly as the server sent them
 * (money arrives as strings) - nothing is parsed into numbers here. Unknown
 * shapes (hand-written 'edited' / 'price_updated' rows, nested objects) are
 * rendered defensively as compact JSON text.
 */
const props = defineProps({
    log: { type: Object, required: true },
});

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function humanizeField(key) {
    const text = String(key).replace(/[_.-]+/g, ' ').trim();

    return text ? text.charAt(0).toUpperCase() + text.slice(1) : String(key);
}

function formatValue(value) {
    if (value === null || value === undefined) return '-';
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    if (typeof value === 'string') return value === '' ? '(empty)' : value;
    if (typeof value === 'object') {
        try {
            return JSON.stringify(value);
        } catch {
            return '-';
        }
    }

    return String(value);
}

const changes = computed(() => (isPlainObject(props.log.changes) ? props.log.changes : null));
const oldValues = computed(() => (isPlainObject(props.log.old_values) ? props.log.old_values : null));

const mode = computed(() => {
    if (props.log.action === 'created') return 'snapshot';
    if (props.log.action === 'deleted') return 'snapshot';
    if (props.log.action === 'updated' || oldValues.value) return 'diff';

    return 'snapshot';
});

const snapshotSource = computed(() => (props.log.action === 'deleted' ? oldValues.value : changes.value));

const snapshotHeading = computed(() => (props.log.action === 'deleted' ? 'Value before deletion' : props.log.action === 'created' ? 'Value' : 'Recorded value'));

const rows = computed(() => {
    if (mode.value === 'diff') {
        const keys = [...new Set([...Object.keys(changes.value ?? {}), ...Object.keys(oldValues.value ?? {})])];

        return keys.map((key) => ({
            key,
            field: humanizeField(key),
            oldValue: formatValue(oldValues.value?.[key]),
            newValue: formatValue(changes.value?.[key]),
            hasOld: !!oldValues.value && key in oldValues.value,
        }));
    }

    return Object.entries(snapshotSource.value ?? {}).map(([key, value]) => ({
        key,
        field: humanizeField(key),
        value: formatValue(value),
    }));
});

// A non-object payload (string, list) cannot be tabulated; show it verbatim.
const rawFallback = computed(() => {
    if (rows.value.length > 0) return null;

    const raw = props.log.action === 'deleted' ? props.log.old_values : props.log.changes;

    return raw === null || raw === undefined || (isPlainObject(raw) && Object.keys(raw).length === 0) ? null : formatValue(raw);
});

const thClass = 'border-b-[1.5px] border-border px-[9px] py-2 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase';
const tdClass = 'border-b border-border px-[9px] py-2 align-top break-words';
</script>

<template>
    <div>
        <div v-if="rows.length > 0" class="w-full overflow-x-auto">
            <table class="w-full border-collapse text-[12.5px] text-text-base">
                <thead>
                    <tr v-if="mode === 'diff'">
                        <th :class="thClass">Field</th>
                        <th :class="thClass">Old value</th>
                        <th :class="thClass">New value</th>
                    </tr>
                    <tr v-else>
                        <th :class="thClass">Field</th>
                        <th :class="thClass">{{ snapshotHeading }}</th>
                    </tr>
                </thead>
                <tbody>
                    <template v-if="mode === 'diff'">
                        <tr v-for="row in rows" :key="row.key">
                            <td :class="[tdClass, 'font-semibold text-text-strong']">{{ row.field }}</td>
                            <td :class="[tdClass, row.hasOld ? 'bg-danger-bg text-danger line-through' : 'text-text-muted']">{{ row.oldValue }}</td>
                            <td :class="[tdClass, 'bg-success-bg text-success']">{{ row.newValue }}</td>
                        </tr>
                    </template>
                    <template v-else>
                        <tr v-for="row in rows" :key="row.key">
                            <td :class="[tdClass, 'font-semibold text-text-strong']">{{ row.field }}</td>
                            <td :class="tdClass">{{ row.value }}</td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <p v-else-if="rawFallback" class="text-xs break-all text-text-base">{{ rawFallback }}</p>
        <p v-else class="text-xs text-text-muted">No field-level details were recorded for this entry.</p>
    </div>
</template>
