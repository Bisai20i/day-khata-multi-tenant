<script setup>
import { computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { AlertTriangle, Check } from '@lucide/vue';
import Modal from '@/components/ui/Modal.vue';
import Button from '@/components/ui/Button.vue';
import Label from '@/components/ui/Label.vue';
import CheckboxField from '@/components/ui/CheckboxField.vue';

const props = defineProps({
    open: { type: Boolean, default: false },
    /** POST target of the central.tenants.cbms-logs.mark-sent route. */
    url: { type: String, required: true },
    documentLabel: { type: String, default: '' },
});

const emit = defineEmits(['update:open']);

const MIN_NOTE_LENGTH = 5;

const form = useForm({ note: '', confirm: false });

const noteTooShort = computed(() => form.note.trim().length < MIN_NOTE_LENGTH);
const canSubmit = computed(() => !noteTooShort.value && form.confirm && !form.processing);

// Fields other than note/confirm (e.g. a rule the server rejected the action for).
const otherErrors = computed(() =>
    Object.entries(form.errors)
        .filter(([key]) => key !== 'note' && key !== 'confirm')
        .map(([, message]) => message),
);

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            form.reset();
            form.clearErrors();
        }
    },
);

function submit() {
    if (!canSubmit.value) {
        return;
    }

    form.transform((data) => ({ note: data.note.trim(), confirm: true })).post(props.url, {
        preserveScroll: true,
        onSuccess: () => emit('update:open', false),
    });
}
</script>

<template>
    <Modal
        :open="open"
        title="Mark as sent to IRD"
        :description="documentLabel"
        size="lg"
        @update:open="(value) => !form.processing && emit('update:open', value)"
    >
        <form id="cbms-mark-sent-form" class="flex flex-col gap-4" @submit.prevent="submit">
            <div class="flex items-start gap-2 border-[1.5px] border-warning-bg bg-warning-bg p-3" role="note">
                <AlertTriangle class="mt-0.5 size-4 shrink-0 text-warning-text" aria-hidden="true" />
                <p class="text-sm text-warning-text">
                    Only use this after you checked the IRD portal and IRD already holds this document. Nothing is
                    sent to IRD; the log is just recorded as sent, and anything waiting on it is released.
                </p>
            </div>

            <div>
                <Label for="cbms-mark-sent-note" class="mb-1.5">Note (what you checked)</Label>
                <textarea
                    id="cbms-mark-sent-note"
                    v-model="form.note"
                    rows="4"
                    required
                    :minlength="MIN_NOTE_LENGTH"
                    :aria-invalid="form.errors.note ? 'true' : undefined"
                    :aria-describedby="form.errors.note ? 'cbms-mark-sent-note-error' : 'cbms-mark-sent-note-help'"
                    class="w-full border-[1.5px] border-border bg-bg-subtle px-3 py-2 text-[13px] text-text-base outline-none transition-colors duration-150 placeholder:text-text-faint focus:border-primary focus:bg-white focus:[box-shadow:0_0_0_3px_var(--color-primary-focus-ring)] aria-invalid:border-danger"
                    placeholder="e.g. Found invoice 123 on the IRD portal on 2083-08-30"
                />
                <p v-if="form.errors.note" id="cbms-mark-sent-note-error" class="mt-1.5 text-sm text-danger" role="alert">{{ form.errors.note }}</p>
                <p v-else id="cbms-mark-sent-note-help" class="mt-1.5 text-xs text-text-muted">At least {{ MIN_NOTE_LENGTH }} characters. This is kept in the activity log.</p>
            </div>

            <div>
                <CheckboxField
                    id="cbms-mark-sent-confirm"
                    v-model="form.confirm"
                    label="I confirmed on the IRD portal that IRD already holds this document."
                    :hint-as-tooltip="false"
                />
                <p v-if="form.errors.confirm" class="mt-1.5 text-sm text-danger" role="alert">{{ form.errors.confirm }}</p>
            </div>

            <div v-if="otherErrors.length > 0" class="border-[1.5px] border-danger bg-danger-bg p-3" role="alert">
                <p v-for="message in otherErrors" :key="message" class="text-sm text-danger">{{ message }}</p>
            </div>
        </form>

        <template #footer>
            <Button variant="secondary" tone="neutral" :disabled="form.processing" @click="emit('update:open', false)">Cancel</Button>
            <Button type="submit" form="cbms-mark-sent-form" variant="primary" tone="success" :loading="form.processing" :disabled="!canSubmit">
                <Check class="size-4" aria-hidden="true" />
                Mark as sent
            </Button>
        </template>
    </Modal>
</template>
