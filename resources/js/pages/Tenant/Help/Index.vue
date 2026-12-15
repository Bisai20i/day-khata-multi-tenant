<script setup>
import { Download } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Button from '@/components/ui/Button.vue';
import Card from '@/components/ui/Card.vue';
import PageHeader from '@/components/ui/PageHeader.vue';

defineOptions({ layout: AppLayout });

/**
 * In-app Help (ird.md T-M2). The sections come from the server
 * (App\Support\Help\ManualContent), the same source as the downloadable PDF
 * manual, so this page only lays them out and never carries its own text.
 */
defineProps({
    sections: { type: Array, default: () => [] },
    revision: { type: String, default: '' },
});

useLayoutChrome('Help');
</script>

<template>
    <div>
        <PageHeader
            title="Help"
            description="How Day Khata handles billing, IRD rules, reports and backups. The same text is available as a printable PDF."
        >
            <Button as="a" href="/help/manual" variant="secondary" tone="purple">
                <Download class="h-[14px] w-[14px]" aria-hidden="true" />
                Download PDF
            </Button>
        </PageHeader>

        <Card variant="panel" class="mb-4">
            <nav aria-label="Help contents">
                <p class="mb-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Contents</p>
                <ul class="grid gap-1 text-[13px] sm:grid-cols-2">
                    <li v-for="section in sections" :key="section.id">
                        <a :href="`#${section.id}`" class="font-semibold text-primary hover:underline">{{ section.title }}</a>
                    </li>
                </ul>
            </nav>
            <p v-if="revision" class="mt-3 text-[12px] text-text-muted">Manual revision {{ revision }}</p>
        </Card>

        <section
            v-for="section in sections"
            :id="section.id"
            :key="section.id"
            class="mb-4 scroll-mt-4"
            :aria-labelledby="`${section.id}-title`"
        >
            <Card variant="panel">
                <h3 :id="`${section.id}-title`" class="mb-1.5 text-[15px] font-bold text-text-strong">{{ section.title }}</h3>
                <p class="mb-2 max-w-4xl text-[13px] text-text-base">{{ section.intro }}</p>
                <ul v-if="section.points.length > 0" class="max-w-4xl list-disc space-y-1 pl-5 text-[13px] text-text-base">
                    <li v-for="(point, index) in section.points" :key="index">{{ point }}</li>
                </ul>
                <p
                    v-if="section.note"
                    class="mt-3 max-w-4xl border-l-[3px] border-primary bg-white px-3 py-2 text-[12.5px] text-text-base"
                >
                    <strong>Note:</strong> {{ section.note }}
                </p>
            </Card>
        </section>
    </div>
</template>
