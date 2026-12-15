<script setup>
import { computed, reactive } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Download, FileArchive, RotateCcw } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Badge from '@/components/ui/Badge.vue';
import Button from '@/components/ui/Button.vue';
import Card from '@/components/ui/Card.vue';
import FormField from '@/components/ui/FormField.vue';
import FormSection from '@/components/ui/FormSection.vue';
import Input from '@/components/ui/Input.vue';
import PageHeader from '@/components/ui/PageHeader.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    documents: { type: Array, default: () => [] },
    fields: { type: Array, default: () => [] },
    missing: { type: Array, default: () => [] },
});

useLayoutChrome('IRD Registration');

const page = usePage();

const groups = [
    { key: 'applicant', title: 'Applicant', description: 'The software provider applying for registration.' },
    { key: 'software', title: 'Software', description: 'Name and version printed on every document.' },
    {
        key: 'hosting',
        title: 'Hosting',
        description: 'Facts only the hosting operator can confirm. Leave a field empty and the document shows it as "to be provided".',
    },
];

// Values start from config/ird_registration.php; edits here only change the
// next download and are never saved (or kept in the browser).
const defaults = Object.fromEntries(props.fields.map((field) => [field.name, field.value ?? '']));
const values = reactive({ ...defaults });

const fieldsByGroup = computed(() =>
    Object.fromEntries(groups.map((group) => [group.key, props.fields.filter((field) => field.group === group.key)])),
);

const emptyFields = computed(() => props.fields.filter((field) => String(values[field.name] ?? '').trim() === ''));

const isEdited = computed(() => props.fields.some((field) => values[field.name] !== defaults[field.name]));

function queryString() {
    const params = new URLSearchParams();

    for (const field of props.fields) {
        const value = String(values[field.name] ?? '').trim();

        if (value !== '') {
            params.set(field.name, value);
        }
    }

    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

function pdfUrl(slug) {
    return `/ird-registration/${encodeURIComponent(slug)}/pdf${queryString()}`;
}

const zipUrl = computed(() => `/ird-registration/zip${queryString()}`);

function resetValues() {
    Object.assign(values, defaults);
}

function errorFor(name) {
    return page.props.errors?.[name] ?? '';
}
</script>

<template>
    <div class="flex flex-1 flex-col gap-8">
        <PageHeader
            title="IRD registration documents"
            description="Documents for the IRD software registration (Schedules 3 and 7). Fill in the applicant and hosting details, then download each PDF or all of them as one ZIP."
        >
            <Button as="a" :href="zipUrl" variant="primary" tone="purple">
                <FileArchive class="size-4" />
                Download all (ZIP)
            </Button>
        </PageHeader>

        <Card title="Documents">
            <ul class="divide-y divide-border">
                <li v-for="document in documents" :key="document.slug" class="flex flex-wrap items-center justify-between gap-3 py-2.5">
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-semibold text-text-strong">{{ document.title }}</span>
                            <Badge v-if="!document.submit" variant="neutral">Internal</Badge>
                        </div>
                        <p class="text-[13px] text-text-muted">{{ document.description }}</p>
                    </div>
                    <Button as="a" :href="pdfUrl(document.slug)" variant="secondary" tone="neutral">
                        <Download class="size-4" />
                        PDF
                    </Button>
                </li>
            </ul>
            <p class="mt-2 text-[13px] text-text-muted">The ZIP holds every document except the internal ones.</p>
        </Card>

        <div v-if="emptyFields.length" class="border-[1.5px] border-border bg-warning-bg p-3 text-[13px] text-warning-text">
            {{ emptyFields.length }} field(s) are still empty and will print as "to be provided":
            {{ emptyFields.map((field) => field.label).join(', ') }}.
        </div>

        <div class="flex flex-col gap-8">
            <FormSection v-for="group in groups" :key="group.key" :title="group.title" :description="group.description">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <FormField
                        v-for="field in fieldsByGroup[group.key]"
                        :key="field.name"
                        v-slot="{ describedBy }"
                        :label="field.label"
                        :for="field.name"
                        :help="`Placeholder {{${field.token}}}`"
                        :error="errorFor(field.name)"
                    >
                        <Input :id="field.name" v-model="values[field.name]" type="text" maxlength="255" autocomplete="off" :aria-describedby="describedBy" />
                    </FormField>
                </div>
            </FormSection>
        </div>

        <div class="flex justify-end">
            <Button variant="secondary" tone="neutral" type="button" :disabled="!isEdited" @click="resetValues">
                <RotateCcw class="size-4" />
                Reset to saved settings
            </Button>
        </div>
    </div>
</template>
