<script setup>
import { computed } from 'vue';
import Modal from '@/components/ui/Modal.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Label from '@/components/ui/Label.vue';

const props = defineProps({
    // The sale being cancelled (null = closed).
    sale: { type: Object, default: null },
    // The page's useForm({ reason }) - the page owns the POST and its errors.
    form: { type: Object, required: true },
    // IRD mode is on: the reason is mandatory and at least 10 characters.
    irdMode: { type: Boolean, default: false },
});

const emit = defineEmits(['update:open', 'submit']);

const MIN_REASON_LENGTH = 10;

// A printed (ird_locked) bill is never reversed: the server issues a credit note.
const byCreditNote = computed(() => !!props.sale?.ird_locked);
const minLength = computed(() => (props.irdMode ? MIN_REASON_LENGTH : 1));
const reasonLongEnough = computed(() => props.form.reason.trim().length >= minLength.value);

function submit() {
    if (!reasonLongEnough.value || props.form.processing) return;
    emit('submit');
}
</script>

<template>
    <Modal :open="!!sale" :title="byCreditNote ? 'Cancel by credit note' : 'Cancel sale'" size="compact" @update:open="(value) => emit('update:open', value)">
        <form class="flex flex-col gap-4" @submit.prevent="submit">
            <p v-if="byCreditNote" class="text-sm text-text-muted">
                This invoice has been printed, so it cannot be deleted or reversed. A credit note will be issued against it and the invoice itself is kept on record. This cannot be undone.
            </p>
            <p v-else class="text-sm text-text-muted">
                This posts a reversing entry for this sale. This cannot be undone.
            </p>
            <div>
                <Label class="mb-1">Reason <span class="text-danger">*</span></Label>
                <Input v-model="form.reason" type="text" placeholder="Reason for cancellation" required :minlength="minLength" />
                <p v-if="irdMode" class="mt-1 text-xs text-text-muted">At least {{ MIN_REASON_LENGTH }} characters are required.</p>
                <p v-if="form.errors.reason" class="mt-1 text-sm text-danger">{{ form.errors.reason }}</p>
            </div>
        </form>

        <template #footer>
            <Button variant="secondary" tone="neutral" type="button" @click="emit('update:open', false)">Back</Button>
            <Button variant="primary" tone="purple" type="button" :disabled="form.processing || !reasonLongEnough" @click="submit">
                {{ byCreditNote ? 'Issue credit note' : 'Confirm cancellation' }}
            </Button>
        </template>
    </Modal>
</template>
