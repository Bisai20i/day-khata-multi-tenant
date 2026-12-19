<script setup>
import { computed } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import Card from '@/components/ui/Card.vue';
import Input from '@/components/ui/Input.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import Label from '@/components/ui/Label.vue';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

const props = defineProps({
    form: { type: Object, required: true },
    bankAccounts: { type: Array, default: () => [] },
    // Saved boilerplate lines a cashier can drop into Narration (audit
    // section 4 polish, "note templates") - see SaleController
    // ::storeNoteTemplate()/destroyNoteTemplate().
    noteTemplates: { type: Array, default: () => [] },
    showBankField: { type: Boolean, default: false },
    showPartialFields: { type: Boolean, default: false },
});

const t = useSalesEntryLabels();
const paymentModeOptions = computed(() => [
    { value: 'cash', label: t('Cash') },
    { value: 'bank', label: t('Bank') },
    { value: 'partial', label: t('Partial (cash + bank)') },
    { value: 'credit', label: t('Credit') },
]);

const bankAccountOptions = computed(() =>
    props.bankAccounts.map((a) => ({ value: a.id, label: a.code ? `${a.code} - ${a.name}` : a.name })),
);

// Saved-note dropdown: picking one just fills Narration - the cashier is
// still free to edit it afterwards, this never re-fires on its own.
const noteTemplateOptions = computed(() => props.noteTemplates.map((n) => ({ value: n.id, label: n.text })));

function applyNoteTemplate(templateId) {
    const template = props.noteTemplates.find((n) => n.id === templateId);
    if (template) props.form.narration = template.text;
}

const noteTemplateForm = useForm({ text: '' });

/** Saves the current Narration text as a reusable template for next time. */
function saveNoteTemplate() {
    const text = props.form.narration.trim();
    if (!text) return;

    noteTemplateForm.text = text;
    noteTemplateForm.post('/sales/note-templates', {
        preserveScroll: true,
        preserveState: true,
    });
}
</script>

<template>
    <!-- Payment and Notes side by side - both are quick, secondary
         fields that don't need a full-width row each. -->
    <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
        <!-- Payment: its own clearly-labelled section - burying this
             inside a generic "Notes" card made it too easy to miss that
             the payment type/details live down here now. -->
        <Card variant="panel" class="!p-4">
            <template #title>
                <div class="flex items-center gap-1">
                    <span>{{ t('Payment') }}</span>
                    <InfoTip :text="t('Credit = customer pays later and the amount goes on their account.')" />
                    <span id="sale-payment-help" class="sr-only">{{ t('Credit = customer pays later and the amount goes on their account.') }}</span>
                </div>
            </template>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <Label for="sale-payment-mode" class="mb-1">{{ t('Payment type') }} <span class="text-danger" aria-hidden="true">*</span></Label>
                    <Select id="sale-payment-mode" v-model="form.payment_mode" :options="paymentModeOptions" aria-describedby="sale-payment-help" />
                </div>
                <div v-if="showBankField">
                    <Label class="mb-1">{{ t('Bank account') }} <span class="text-danger">*</span></Label>
                    <Combobox
                        :model-value="form.bank_account_id"
                        :options="bankAccountOptions"
                        :placeholder="t('Select bank account')"
                        @update:model-value="(v) => (form.bank_account_id = v)"
                    />
                    <p v-if="bankAccountOptions.length === 0" class="mt-1 text-xs text-amber-600">{{ t('No bank accounts found. Create a bank account under Chart of Accounts to select here.') }}</p>
                    <p v-if="form.errors.bank_account_id" class="mt-1 text-sm text-danger">{{ form.errors.bank_account_id }}</p>
                </div>
            </div>

            <div v-if="showPartialFields" class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <Label for="sale-cash-amount" class="mb-1">{{ t('Cash received (Rs)') }} <span class="text-danger" aria-hidden="true">*</span></Label>
                    <Input id="sale-cash-amount" v-model="form.cash_amount" type="number" min="0" step="0.01" placeholder="0.00" required aria-describedby="sale-cash-error" />
                    <p v-if="form.errors.cash_amount" id="sale-cash-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.cash_amount }}</p>
                </div>
                <div>
                    <Label for="sale-bank-amount" class="mb-1">{{ t('Bank received (Rs)') }} <span class="text-danger" aria-hidden="true">*</span></Label>
                    <Input id="sale-bank-amount" v-model="form.bank_amount" type="number" min="0" step="0.01" placeholder="0.00" required aria-describedby="sale-bank-error" />
                    <p v-if="form.errors.bank_amount" id="sale-bank-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.bank_amount }}</p>
                </div>
            </div>
        </Card>

        <!-- Notes: narration only - kept as its own, visually lighter
             section now that Payment has its own card. -->
        <Card variant="panel" :title="t('Notes')" class="!p-4">
            <Label for="sale-narration" class="mb-1">{{ t('Narration (printed on the bill)') }}</Label>
            <div class="flex gap-2">
                <Input id="sale-narration" v-model="form.narration" type="text" :placeholder="t('Optional')" class="flex-1">
                    <template #addon>
                        <button
                            type="button"
                            class="flex h-9 w-9 shrink-0 items-center justify-center text-text-muted hover:text-primary disabled:cursor-not-allowed disabled:opacity-50"
                            :title="t('Save this narration as a reusable note')"
                            :disabled="!form.narration.trim() || noteTemplateForm.processing"
                            @click="saveNoteTemplate"
                        >
                            <Plus class="h-3.5 w-3.5" />
                        </button>
                    </template>
                </Input>
                <!-- Saved-note picker: fills Narration above, still freely
                     editable afterwards. -->
                <Select
                    v-if="noteTemplateOptions.length"
                    :model-value="null"
                    :options="noteTemplateOptions"
                    :placeholder="t('Saved notes')"
                    class="w-48"
                    @update:model-value="applyNoteTemplate"
                />
            </div>
        </Card>
    </div>
</template>
