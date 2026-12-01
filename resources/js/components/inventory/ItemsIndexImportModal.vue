<script setup>
import { ref, watch } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import Button from '@/components/ui/Button.vue';
import Modal from '@/components/ui/Modal.vue';
import Label from '@/components/ui/Label.vue';

const page = usePage();

const importModalOpen = ref(false);
const importForm = useForm({ file: null });
const importResult = ref(null);

// Same flash-watch reasoning as flash.status above: the import submit
// redirects back to this same route + component instead of navigating away.
watch(
    () => page.props.flash?.importResult,
    (result) => {
        if (result) importResult.value = result;
    },
);

function openImport() {
    importForm.reset();
    importForm.clearErrors();
    importResult.value = null;
    importModalOpen.value = true;
}

function closeImportModal() {
    importModalOpen.value = false;
    importForm.reset();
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

function onImportFileChange(event) {
    importForm.file = event.target.files[0] ?? null;
}

function submitImport() {
    importForm.post('/items/import', { forceFormData: true });
}

defineExpose({ openImport });
</script>

<template>
        <Modal :open="importModalOpen" title="Bulk import items" @update:open="onImportModalOpenChange">
            <div v-if="!importResult" class="flex flex-col gap-4">
                <p class="text-[13px] text-text-muted">
                    Download the template, fill in one item per row (category/subcategory are matched by name),
                    then upload the completed CSV file. Rows with a missing name/unit, an unknown category,
                    subcategory or posting account, or a name or barcode already in use (or repeated in the file)
                    are errors. If any row is invalid, nothing is imported and every problem row is listed so
                    you can fix the file and upload it again. The optional <strong>posting_account</strong> column takes
                    an expense or fixed asset account code such as EXE8.
                </p>
                <div class="flex flex-wrap items-center gap-3">
                    <a
                        href="/items/import/sample-excel"
                        class="inline-flex items-center gap-1.5 rounded border border-primary bg-primary px-3 py-1.5 text-[12.5px] font-bold text-white shadow-sm hover:bg-primary/90 transition-colors"
                    >
                        Download Sample Excel (.xlsx)
                    </a>
                    <a
                        href="/items/import/template"
                        class="inline-flex items-center gap-1.5 text-[12.5px] font-bold text-text-muted hover:text-primary hover:underline"
                    >
                        Download CSV template
                    </a>
                </div>
                <div>
                    <Label for="item-import-file" class="mb-1">
                        Excel or CSV file <span class="text-danger">*</span>
                    </Label>
                    <input
                        id="item-import-file"
                        type="file"
                        accept=".csv,.xlsx,.xls,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        class="w-full border-[1.5px] border-border bg-bg-subtle px-3 py-2 text-[13px] text-text-base outline-none file:mr-3 file:cursor-pointer file:border-0 file:bg-primary-tint file:px-3 file:py-1.5 file:text-[12px] file:font-bold file:text-primary"
                        @change="onImportFileChange"
                    />
                    <p v-if="importForm.errors.file" class="mt-1 text-sm text-danger">{{ importForm.errors.file }}</p>
                </div>
            </div>

            <div v-else class="flex flex-col gap-4">
                <p v-if="importResult.skipped.length" class="text-[13px] font-semibold text-danger">
                    Nothing was imported. Fix the {{ importResult.skipped.length }} row(s) below and upload the file again.
                </p>
                <p v-else class="text-[13px] font-semibold text-text-base">
                    Imported {{ importResult.imported }} row(s).
                </p>
                <div v-if="importResult.skipped.length" class="max-h-64 overflow-auto border-[1.5px] border-border">
                    <table class="w-full text-left text-[12px]">
                        <thead class="bg-bg-subtle">
                            <tr>
                                <th class="px-2 py-1.5">Row</th>
                                <th class="px-2 py-1.5">Name</th>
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
                        :disabled="importForm.processing || !importForm.file"
                        @click="submitImport"
                    >
                        Import
                    </Button>
                </template>
                <template v-else>
                    <Button variant="primary" tone="purple" type="button" @click="closeImportModal">Done</Button>
                </template>
            </template>
        </Modal>
</template>
