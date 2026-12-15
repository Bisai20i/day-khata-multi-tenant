<script setup>
import { computed, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { Check, Info, RotateCw } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import { useToast } from '@/composables/useToast';
import { useConfirm } from '@/composables/useConfirm';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import CbmsStatusBadge from './components/CbmsStatusBadge.vue';
import CbmsLogDetails from './components/CbmsLogDetails.vue';
import CbmsLogPayloads from './components/CbmsLogPayloads.vue';
import MarkSentDialog from './components/MarkSentDialog.vue';
import { displayText, statusLabel } from './components/cbmsFormat';

defineOptions({ layout: AppLayout });

const props = defineProps({
    tenant: { type: Object, required: true },
    log: { type: Object, required: true },
    canRetry: { type: Boolean, default: false },
    canMarkSent: { type: Boolean, default: false },
    waitingReturns: { type: Number, default: 0 },
});

const page = usePage();
const { toast } = useToast();
const { confirm } = useConfirm();

const documentName = computed(() => props.log.document_label ?? props.log.invoice_number ?? `#${props.log.id}`);
useLayoutChrome(() => `CBMS log - ${documentName.value}`);

// Retry / mark-as-sent redirect back to this page, so Inertia patches the
// mounted instance; watch the flash (immediate for the first load) to toast each result.
// The flash object is replaced on every response, so watching it (not the string)
// also toasts a repeat of the same message. The colour follows the log's status after
// the action: only a sent log reads as success, a failed/needs-review one as an error.
watch(
    () => page.props.flash,
    (flash) => {
        if (!flash?.status) return;
        const variant = props.log.status === 'sent' ? 'success' : ['failed', 'needs_review'].includes(props.log.status) ? 'danger' : 'default';
        toast({ message: flash.status, variant });
    },
    { immediate: true },
);

// A rejected action (e.g. the log changed state meanwhile) comes back as a validation
// error. Note/confirm errors belong to the dialog, which shows its own.
const pageErrors = computed(() =>
    Object.entries(page.props.errors ?? {})
        .filter(([key]) => key !== 'note' && key !== 'confirm')
        .map(([, message]) => message),
);

const indexUrl = computed(() => `/tenants/${props.tenant.id}/cbms-logs`);
const logUrl = computed(() => `${indexUrl.value}/${props.log.id}`);

const retrying = ref(false);
const showMarkSent = ref(false);

async function retry() {
    const confirmed = await confirm({
        title: 'Retry sending to IRD',
        message: `This sends ${documentName.value} to IRD (CBMS) again right away. If IRD already holds it, check the IRD portal first and use "Mark as sent" instead.`,
        tone: 'blue',
        confirmLabel: 'Send again',
    });

    if (!confirmed) {
        return;
    }

    router.post(
        `${logUrl.value}/retry`,
        {},
        { preserveScroll: true, onStart: () => (retrying.value = true), onFinish: () => (retrying.value = false) },
    );
}
</script>

<template>
    <div>
        <PageHeader :title="documentName" :back-href="indexUrl" back-label="All CBMS logs" :description="`${tenant.name ?? tenant.id} - IRD (CBMS) sync log`">
            <template #meta>
                <CbmsStatusBadge :status="log.status" />
            </template>

            <Button v-if="canRetry" variant="secondary" tone="blue" :loading="retrying" :disabled="showMarkSent" @click="retry">
                <RotateCw class="size-4" aria-hidden="true" />
                Retry
            </Button>
            <Button v-if="canMarkSent" variant="primary" tone="success" :disabled="retrying" @click="showMarkSent = true">
                <Check class="size-4" aria-hidden="true" />
                Mark as sent
            </Button>
        </PageHeader>

        <div v-if="pageErrors.length > 0" class="mb-5 border-[1.5px] border-danger bg-danger-bg p-3" role="alert">
            <p v-for="message in pageErrors" :key="message" class="text-sm text-danger">{{ message }}</p>
        </div>

        <div v-if="waitingReturns > 0" class="mb-5 flex items-start gap-2 border-[1.5px] border-border bg-primary-tint p-3" role="note">
            <Info class="mt-0.5 size-4 shrink-0 text-primary" aria-hidden="true" />
            <p class="text-sm text-text-base">
                {{ waitingReturns }} credit note{{ waitingReturns === 1 ? ' is' : 's are' }} waiting for this bill; they will be sent after you mark it as sent.
            </p>
        </div>

        <Card variant="panel" title="Status" class="mb-5 bg-bg-surface p-4 sm:p-5">
            <div class="flex flex-wrap items-center gap-3">
                <CbmsStatusBadge :status="log.status" />
                <span class="text-sm text-text-muted">{{ statusLabel(log.status) }} - {{ log.attempts ?? 0 }} attempt{{ Number(log.attempts ?? 0) === 1 ? '' : 's' }} so far</span>
            </div>
            <p v-if="log.error_message" class="mt-3 text-sm break-words text-text-strong">{{ log.error_message }}</p>
            <p v-else class="mt-3 text-sm text-text-muted">No message from IRD or the sender.</p>
            <p v-if="canRetry" class="mt-3 text-xs text-text-muted">
                Retry sends this document to IRD again straight away. If IRD already has it, check the IRD portal and use Mark as sent instead.
            </p>
            <p v-if="log.last_response_code" class="mt-1 text-xs text-text-muted">Last IRD code: {{ displayText(log.last_response_code) }}</p>
        </Card>

        <CbmsLogDetails :log="log" />

        <h3 class="mt-6 mb-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Technical details</h3>
        <CbmsLogPayloads :request-payload="log.request_payload" :response-body="log.response_body" />

        <MarkSentDialog v-if="canMarkSent" v-model:open="showMarkSent" :url="`${logUrl}/mark-sent`" :document-label="documentName" />
    </div>
</template>
