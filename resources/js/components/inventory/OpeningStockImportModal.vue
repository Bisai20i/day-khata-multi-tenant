<script setup>
import { computed, ref, watch } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import { FileSpreadsheet } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';
import Modal from '@/components/ui/Modal.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Combobox from '@/components/ui/Combobox.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Label from '@/components/ui/Label.vue';
import { todayInKathmandu } from '@/lib/format.js';

const props = defineProps({
    stores: { type: Array, default: () => [] },
    // True once an opening-stock file has been imported, so the modal can
    // warn that a second one replaces the first.
    hasOpeningStockImport: { type: Boolean, default: false },
});

const page = usePage();

const storeOptions = computed(() => props.stores.map((s) => ({ value: s.id, label: s.name })));

const importModalOpen = ref(false);
// Today in Kathmandu, not the UTC day (contract C8).
const importForm = useForm({ file: null, date: todayInKathmandu(), store_id: null });
const importResult = ref(null);

// The import submit redirects back to the opening stock page, so the result
// arrives as a flash prop; immediate covers a fresh mount.
watch(
    () => page.props.flash?.importResult,
    (result) => {
        if (result) {
            importResult.value = result;
            importModalOpen.value = true;
        }
    },
    { immediate: true },
);

function openImport() {
    importForm.reset();
    importForm.date = todayInKathmandu();
    importForm.clearErrors();
    importResult.value = null;
    importModalOpen.value = true;
}

function closeImportModal() {
    importModalOpen.value = false;
    importForm.reset();
    importForm.date = todayInKathmandu();
    importForm.clearErrors();
    importResult.value = null;
}

function onImportModalOpenChange(value) {
    if (value) {
        importModalOpen.value = true;
    } else {
        closeImportModal();
    }
}

// A rejected file (any bad row blocks the whole import) goes back to the
// upload step with the modal still open: only the chosen file is cleared -
// the file input is re-created empty by the v-if branch - while date and
// store keep what the user picked.
function retryImport() {
    importForm.file = null;
    importForm.clearErrors();
    importResult.value = null;
}

function onImportFileChange(event) {
    importForm.file = event.target.files[0] ?? null;
}

function submitImport() {
    importForm.post('/stock-adjustments/opening-stock/import', { forceFormData: true });
}

defineExpose({ open: openImport });
</script>

<template>
    <Modal :open="importModalOpen" title="Import opening stock" @update:open="onImportModalOpenChange">
        <div v-if="!importResult" class="flex flex-col gap-4">
            <p class="text-[13px] text-text-muted">
                Download the template, fill in one item per row (items are matched by exact name), then
                upload the completed CSV file. Every row is posted as an "opening" stock adjustment line on
                the date and store below, and the total is posted to the ledger as Opening Stock. The file is
                imported all-or-nothing: if any row has an unknown item, a non-stockable item, an invalid
                quantity or cost, or a repeated item, nothing is imported and every problem row is listed
                so you can fix the file and upload it again.
            </p>
            <p
                v-if="hasOpeningStockImport"
                class="border-[1.5px] border-warning-text bg-warning-bg px-3 py-2 text-[13px] text-warning-text"
            >
                Opening stock has already been imported. Importing again <strong>replaces</strong> it: the
                previous opening batch is cancelled, its quantities and its ledger entry reversed, and this
                file becomes the opening stock. Nothing is added on top.
            </p>
            <div class="flex flex-wrap items-center gap-3">
                <Button as="a" href="/stock-adjustments/opening-stock/sample-excel" variant="secondary" tone="purple">
                    <FileSpreadsheet class="h-[14px] w-[14px]" aria-hidden="true" />
                    Download Sample Excel (.xlsx)
                </Button>
                <a
                    href="/stock-adjustments/opening-stock/template"
                    class="inline-flex items-center gap-1.5 text-[12.5px] font-bold text-text-muted hover:text-primary hover:underline"
                >
                    Download CSV template
                </a>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <Label class="mb-1">Date <span class="text-danger">*</span></Label>
                    <NepaliDateInput v-model="importForm.date" required />
                    <p v-if="importForm.errors.date" class="mt-1 text-sm text-danger">{{ importForm.errors.date }}</p>
                </div>
                <div>
                    <div class="mb-1 flex items-center gap-1">
                        <Label>Store</Label>
                        <InfoTip text="Opening stock is the quantity you already had when you started using the system." />
                    </div>
                    <Combobox
                        :model-value="importForm.store_id"
                        :options="storeOptions"
                        placeholder="Default store"
                        @update:model-value="(v) => (importForm.store_id = v)"
                    />
                    <p v-if="importForm.errors.store_id" class="mt-1 text-sm text-danger">{{ importForm.errors.store_id }}</p>
                </div>
            </div>

            <div>
                <Label for="opening-stock-import-file" class="mb-1">
                    Excel or CSV file <span class="text-danger">*</span>
                </Label>
                <input
                    id="opening-stock-import-file"
                    type="file"
                    accept=".csv,.xlsx,.xls,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                    class="w-full border-[1.5px] border-border bg-bg-subtle px-3 py-2 text-[13px] text-text-base outline-none file:mr-3 file:cursor-pointer file:border-0 file:bg-primary-tint file:px-3 file:py-1.5 file:text-[12px] file:font-bold file:text-primary"
                    @change="onImportFileChange"
                />
                <p v-if="importForm.errors.file" class="mt-1 text-sm text-danger">{{ importForm.errors.file }}</p>
                <p v-if="importForm.errors.lines" class="mt-1 text-sm text-danger">{{ importForm.errors.lines }}</p>
            </div>
        </div>

        <div v-else class="flex flex-col gap-4">
            <p v-if="importResult.skipped.length" class="text-[13px] font-semibold text-danger">
                Nothing was imported. Fix the {{ importResult.skipped.length }} row(s) below, then choose
                "Try again" to upload the corrected file - your previous opening stock is unchanged.
            </p>
            <p v-else class="text-[13px] font-semibold text-text-base">
                Imported opening stock for {{ importResult.imported }} item(s).
            </p>
            <p v-if="importResult.replaced" class="text-[13px] text-text-muted">
                The previous opening stock import (#{{ importResult.replaced }}) was cancelled and replaced.
            </p>
            <div v-if="importResult.skipped.length" class="max-h-64 overflow-auto border-[1.5px] border-border">
                <table class="w-full text-left text-[12px]">
                    <thead class="bg-bg-subtle">
                        <tr>
                            <th class="px-2 py-1.5">Row</th>
                            <th class="px-2 py-1.5">Item</th>
                            <th class="px-2 py-1.5">Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in importResult.skipped" :key="item.row" class="border-t border-border">
                            <td class="px-2 py-1.5">{{ item.row }}</td>
                            <td class="px-2 py-1.5">{{ item.name || '-' }}</td>
                            <td class="px-2 py-1.5">{{ item.reason }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <template #footer>
            <template v-if="!importResult">
                <Button variant="secondary" tone="neutral" type="button" @click="closeImportModal">Cancel</Button>
                <Button
                    variant="primary"
                    tone="purple"
                    type="button"
                    :loading="importForm.processing"
                    :disabled="importForm.processing || !importForm.file || !importForm.date"
                    @click="submitImport"
                >
                    Import opening stock
                </Button>
            </template>
            <template v-else>
                <Button
                    v-if="importResult.skipped.length"
                    variant="secondary"
                    tone="neutral"
                    type="button"
                    @click="retryImport"
                >
                    Try again
                </Button>
                <Button variant="primary" tone="purple" type="button" @click="closeImportModal">Done</Button>
            </template>
        </template>
    </Modal>
</template>
