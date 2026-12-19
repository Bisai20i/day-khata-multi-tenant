<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import PosTopBar from '@/components/pos/PosTopBar.vue';
import PosProductPanel from '@/components/pos/PosProductPanel.vue';
import PosCartPanel from '@/components/pos/PosCartPanel.vue';
import PosPaymentPanel from '@/components/pos/PosPaymentPanel.vue';
import PosCustomerModal from '@/components/pos/PosCustomerModal.vue';
import PosSplitModal from '@/components/pos/PosSplitModal.vue';
import PosMergeModal from '@/components/pos/PosMergeModal.vue';
import PosReceiptModal from '@/components/pos/PosReceiptModal.vue';
import PosEstimateModal from '@/components/pos/PosEstimateModal.vue';
import PosShortcutsModal from '@/components/pos/PosShortcutsModal.vue';
import { useToast } from '@/composables/useToast';
import { useOpenFiscalYear } from '@/composables/useOpenFiscalYear';
import { useConfirm } from '@/composables/useConfirm';
import { usePermissions } from '@/composables/usePermissions';
import { usePosCarts } from '@/composables/usePosCarts';
import { usePosCheckout } from '@/composables/usePosCheckout';
import { usePosCustomerBridge } from '@/composables/usePosCustomerBridge';
import { usePosInvoiceType } from '@/composables/usePosInvoiceType';
import { usePosEstimate } from '@/composables/usePosEstimate';
import { usePosShortcuts } from '@/composables/usePosShortcuts';
import { usePosSplit } from '@/composables/usePosSplit';
import { usePosTotals } from '@/composables/usePosTotals';
import { usePosBranch } from '@/composables/usePosBranch';
import { usePosRefresh } from '@/composables/usePosRefresh';
import { useStockScopeLabel } from '@/composables/useStockScopeLabel';
import { compareMoney, formatQuantity } from '@/lib/money';
import { addQuantity, compareQuantity, stepQuantity } from '@/lib/quantity';
import { useSalesEntryLabels, useNepaliEntryTypography } from '@/composables/useSalesEntryLabels';

/**
 * POS / walk-in quick-sale screen. Purely a different UI over the existing
 * `POST /sales` contract (App\Http\Controllers\Tenant\Sales\SaleController::
 * store()) - see resources/js/pages/Tenant/Sales/Create.vue for the same
 * payload shape this page mirrors. No new backend endpoint exists for this
 * page; both the sale itself and "+ New customer" below submit through the
 * app's existing /sales and /customers routes. POST /sales redirects to its
 * own index, so to keep the cashier on /pos (and show a receipt) this page
 * stashes a small snapshot in sessionStorage right before submitting and
 * bounces back once the redirect lands (see usePosCheckout). "+ New customer"
 * posts with `quick_add`, so /customers redirects straight back here and the
 * page stays mounted (see usePosCustomerBridge).
 *
 * The layout, cart-line editing, payment panel, and cart-tab workflow are a
 * close, IA-level replica of the legacy day_khata POS
 * (resources/views/outStock/new-pos.blade.php + pos-modules/*, and
 * docs/pos_user_manual.md / docs/pos_workflow.md), rebuilt with this app's own
 * design tokens and reka-ui-backed components rather than legacy's Bootstrap
 * markup, but matching legacy's always-visible terminal interaction model
 * (top bar with dashboard exit/FY/help/date/invoice-type badge; a 60/40
 * product-grid/cart split; two separate search + barcode boxes; a fixed
 * 2x2 payment grid; a Hold/Save/Save & Print action row) instead of the
 * progressive-disclosure layout an earlier pass shipped (hidden numpad,
 * required Date buried under an options toggle, one blocking modal per
 * action) - see the multi-tenant repo's POS UX rebuild plan for the full
 * comparison. Three spots are a deliberate, confirmed departure from legacy
 * rather than a gap: "+ New customer" stays a modal (legacy's new-tab flow
 * has no way back to the cart), cart drafts are still persisted to
 * localStorage (legacy's "Hold" is a no-op toast - drafts vanish on refresh),
 * and the invoice-type badge is a read-only label except when the company
 * is on "ABIT + Full tax" (or the customer allows both), where it toggles
 * between full and ABIT; PAN is never switched per sale.
 */
defineOptions({ layout: AppLayout });

const { hasOpenFiscalYear, isReadOnly } = useOpenFiscalYear();
// pos.view only opens the till; posting goes through POST /sales (sales.create).
const { can } = usePermissions();
const t = useSalesEntryLabels();
useNepaliEntryTypography();

const props = defineProps({
    customers: { type: Array, default: () => [] },
    areas: { type: Array, default: () => [] },
    items: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    bankAccounts: { type: Array, default: () => [] },
    tdsAccounts: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    // The tenant's protected walk-in customer (audit section 3 "Sales") -
    // every fresh cart defaults to it below, since a counter sale usually
    // has nobody to name; still freely changeable per cart.
    walkInCustomerId: { type: Number, default: null },
    // Legacy's top bar shows "FY: <label>" (new-pos.blade.php) - display only.
    currentFiscalYear: { type: String, default: '' },
    companyName: { type: String, default: '' },
    invoiceSettings: {
        type: Object,
        default: () => ({
            default_vat_rate: '13.00',
            default_store_id: null,
            active_invoice_type: 'full',
            round_off_enabled: false,
            round_off_precision: '1',
        }),
    },
    // The terminal's branch (BranchFormOptions::props(), see usePosBranch).
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
});

const { toast } = useToast();
const layoutChrome = useLayoutChrome('POS');
const { confirm } = useConfirm();

// Legacy searches customers by name OR mobile via two separate boxes; this
// single Combobox field covers both by feeding mobile_no into searchValue
// alongside the label, so typing a phone number still finds the customer.
const customerOptions = computed(() =>
    props.customers.map((c) => ({
        value: c.id,
        label: c.name,
        searchValue: `${c.name} ${c.mobile_no ?? ''}`.trim(),
        meta: c.is_combined ? t('Both') : undefined,
        metaClass: 'text-primary',
    })),
);
const bankAccountOptions = computed(() =>
    props.bankAccounts.map((a) => ({ value: a.id, label: a.code ? `${a.code} - ${a.name}` : a.name })),
);
const tdsAccountOptions = computed(() =>
    props.tdsAccounts.map((a) => ({ value: a.id, label: a.code ? `${a.code} - ${a.name}` : a.name })),
);
const itemsById = computed(() => Object.fromEntries(props.items.map((i) => [i.id, i])));

const searchQuery = ref('');

const {
    form,
    carts,
    activeCartIndex,
    cartTabsScroller,
    makeCart,
    syncActiveCartFromForm,
    cartLabel,
    cartLines,
    cartLineCount,
    switchToCart,
    addCart,
    confirmCloseCart,
    mergeCartInto,
    persistCartsNow,
    restoreCartsFromStorage,
    holdCarts,
    cartLoadToken,
    pickedInvoiceType,
    setPickedInvoiceType,
    nextBillInvoiceType,
} = usePosCarts({ props, searchQuery, confirm, toast, closeMergeModal });

// Which of Full Tax / ABIT / PAN the active cart is sold as, and whether the
// cashier may toggle it (company 'both' is a setting, never a cart's own type).
const { activeInvoiceType, canToggleInvoiceType, setInvoiceType } = usePosInvoiceType({
    props,
    form,
    cartLoadToken,
    pickedInvoiceType,
    setPickedInvoiceType,
});

// One branch per terminal; held carts' stores are re-checked against it.
const { branchId, withBranch, storeOptions, revalidateAndTell, stockBlocksSale } = usePosBranch({ props, form, carts, activeCartIndex, toast });

const activeBranch = computed(() => {
    if (!props.branchOptions || props.branchOptions.length === 0) return null;
    return props.branchOptions.find((b) => b.id === branchId.value) ?? props.branchOptions[0] ?? null;
});
const branchName = computed(() => activeBranch.value?.name ?? '');

/** Clears every line from the active cart after confirming. */
async function clearCart() {
    if (form.lines.length === 0) return;

    const ok = await confirm({
        title: t('Clear the cart?'),
        message: t(
            form.lines.length === 1
                ? 'This removes all {count} item from this sale. It cannot be undone.'
                : 'This removes all {count} items from this sale. It cannot be undone.',
            { count: form.lines.length },
        ),
        tone: 'danger',
        confirmLabel: t('Clear cart'),
    });
    if (!ok) return;

    form.lines = [];
}

// --- Item search + separate barcode scan input --------------------------
// Legacy (new-pos.blade.php) keeps these as two distinct always-visible
// boxes rather than one combined field: a search box that live-filters the
// tile grid by name, and a dedicated barcode box a scanner's Enter-terminated
// input goes into, which does an exact-match lookup and adds straight to the
// cart without touching the grid filter at all.
const searchFieldWrapper = ref(null);
const barcodeQuery = ref('');
const barcodeFieldWrapper = ref(null);

// PosProductPanel / PosTopBar hand their DOM elements back through events so
// the shortcuts composable and usePosCarts' scroll watcher keep their refs.
function setSearchFieldWrapper(element) {
    searchFieldWrapper.value = element;
}

function setBarcodeFieldWrapper(element) {
    barcodeFieldWrapper.value = element;
}

function setCustomerFieldWrapper(element) {
    customerFieldWrapper.value = element;
}

function setCartTabsScroller(element) {
    cartTabsScroller.value = element;
}

// Category filter row above the item grid (skipped entirely when there are
// no categories to show). Clicking the active chip again clears the filter
// back to "All" - mirrors legacy's category tabs.
const activeCategoryId = ref(null);

function selectCategory(id) {
    activeCategoryId.value = activeCategoryId.value === id ? null : id;
}

const filteredItems = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();

    return props.items.filter((item) => {
        if (activeCategoryId.value !== null && item.item_category_id !== activeCategoryId.value) return false;
        if (!q) return true;

        return item.name.toLowerCase().includes(q);
    });
});

// Defensive cap on rendered tiles, mirroring the legacy POS's 60-item cap,
// in case an item catalog grows large. Cheap to keep even if this tenant's
// catalog never gets close to it.
const ITEM_TILE_CAP = 60;
const visibleItems = computed(() => filteredItems.value.slice(0, ITEM_TILE_CAP));

function isOutOfStock(item) {
    return item.is_stockable && item.current_stock != null && compareQuantity(item.current_stock, '0') <= 0;
}

// Sum of an item's quantity across every open cart tab (not just the active
// one) - mirrors legacy's cross-draft stock check, since a cashier can be
// holding the same item in several parallel carts at once.
//
// Free units count: they leave the shelf exactly like paid ones, which is
// also how Sale::post()'s negative-stock check adds them up server-side
// (audit section 3 "Sales"). Warning on the paid quantity alone would let a
// cart that empties the shelf pass silently and then fail at posting.
function totalQuantityAcrossCarts(itemId) {
    return carts.value.reduce((sum, cart, index) => {
        const line = cartLines(cart, index).find((l) => l.item_id === itemId);
        const withBonus = addQuantity(line?.quantity ?? '0', line?.bonus_quantity ?? '0');

        return addQuantity(sum, withBonus ?? line?.quantity ?? '0') ?? sum;
    }, '0.0000');
}

// Names what the tiles' stock covers in a multi-branch company (BR22 C1).
const { stockScopeSuffix } = useStockScopeLabel();

function warnIfOverstock(itemId) {
    const item = itemsById.value[itemId];
    if (!item || !item.is_stockable || item.current_stock == null) return;

    const total = totalQuantityAcrossCarts(itemId);
    if (compareQuantity(total, item.current_stock) > 0) {
        toast({
            message: t('Warning: {item} quantity across carts ({total}) exceeds available stock ({stock}){scope}.', {
                item: item.name,
                total: formatQuantity(total),
                stock: formatQuantity(item.current_stock),
                scope: stockScopeSuffix.value,
            }),
            variant: 'danger',
        });
    }
}

function onSearchKeydown(event) {
    if (event.key !== 'Enter') return;
    event.preventDefault();

    const q = searchQuery.value.trim().toLowerCase();
    if (!q) return;

    const nameExact = props.items.find((item) => item.name.toLowerCase() === q);
    const match = nameExact ?? filteredItems.value[0];

    if (match) addToCart(match);
    searchQuery.value = '';
}

/** Dedicated barcode box: exact match only, never falls back to the grid filter. */
function onBarcodeSubmit() {
    const q = barcodeQuery.value.trim().toLowerCase();
    if (!q) return;

    const match = props.items.find((item) => item.barcode && item.barcode.toLowerCase() === q);
    if (match) {
        addToCart(match);
    } else {
        toast({ message: t('No item found for barcode "{code}".', { code: barcodeQuery.value.trim() }), variant: 'danger' });
    }
    barcodeQuery.value = '';
}

// --- Cart (form.lines) ---------------------------------------------------
function addToCart(item) {
    if (stockBlocksSale.value && isOutOfStock(item)) {
        toast({ message: t('{item} is out of stock.', { item: item.name }), variant: 'danger' });
        return;
    }

    const index = form.lines.findIndex((l) => l.item_id === item.id);

    if (index !== -1) {
        form.lines[index].quantity = stepQuantity(form.lines[index].quantity, 1) ?? form.lines[index].quantity;
        warnIfOverstock(item.id);
        return;
    }

    // Pre-fill from the item's own sale_rate when it has one, so the
    // cashier isn't forced to type a rate for every line by hand - still
    // freely editable, this is just a starting point.
    // `bonus_quantity` is the free-of-charge quantity handed over with the
    // line (audit section 3 "Sales"): it moves stock but is never priced, so
    // the preview below never sees it.
    const rate = item.sale_rate != null ? String(item.sale_rate) : '';
    form.lines.push({ item_id: item.id, quantity: '1', bonus_quantity: '', rate, discount: '', discountType: 'fixed' });
    warnIfOverstock(item.id);
}

function removeLine(index) {
    form.lines.splice(index, 1);
}

function incrementQty(index) {
    const line = form.lines[index];
    line.quantity = stepQuantity(line.quantity, 1) ?? line.quantity;
    warnIfOverstock(line.item_id);
}

function decrementQty(index) {
    const line = form.lines[index];
    const next = stepQuantity(line.quantity, -1);

    if (next === null || compareQuantity(next, '0') <= 0) {
        removeLine(index);
        return;
    }

    line.quantity = next;
    warnIfOverstock(line.item_id);
}

// --- Totals: one preview, identical to the server's calculator -------------
// See usePosTotals (calculateDocument mirrors App\Support\Billing\DocumentCalculator).
const {
    isPanInvoice,
    preview,
    totals,
    roundOffEnabled,
    roundOffPrecision,
    totalBeforeRoundOff,
    isRateMissing,
    previewError,
    settlementDue,
    enteredAmount,
    cashReceived,
    bankReceived,
    totalReceived,
    dueAmount,
    changeAmount,
    hasDue,
    hasChange,
    resolvedPaymentMode,
    showBankAccountField,
    paymentBalanced,
    quickPayFullCash,
    quickPayFullBank,
    quickPayReset,
} = usePosTotals({ props, form, itemsById, activeInvoiceType });

/**
 * Switching a discount between % and Rs.
 *
 * Percentage to flat is exact (the calculator already knows the rupee amount
 * the percentage came to); the other direction would need a division the
 * money module deliberately does not offer, so the field is cleared rather
 * than carrying a silently wrong number across.
 */
function toggleLineDiscountType(index) {
    const line = form.lines[index];

    if (line.discountType === 'percent') {
        const amount = totals.value?.lines[index]?.discount_amount;
        line.discount = amount && amount !== '0.00' ? amount : '';
        line.discountType = 'fixed';

        return;
    }

    line.discount = '';
    line.discountType = 'percent';
}

function toggleHeaderDiscountType() {
    if (form.discount_type === 'percent') {
        const amount = totals.value?.header_discount;
        form.discount = amount && amount !== '0.00' ? amount : '';
        form.discount_type = 'fixed';

        return;
    }

    form.discount = '';
    form.discount_type = 'percent';
}

// --- Split a cart line into a new cart tab ---------------------------------
const { splitModalOpen, splitLineIndex, splitQuantity, openSplitModal, closeSplitModal, confirmSplit } = usePosSplit({
    form,
    carts,
    activeCartIndex,
    makeCart,
    toast,
});

// --- Merge another cart tab into the active one -----------------------------
const mergeModalOpen = ref(false);

function openMergeModal() {
    mergeModalOpen.value = true;
}

function closeMergeModal() {
    mergeModalOpen.value = false;
}

// --- Customer picker + quick "+ New customer" -----------------------------
const customerFieldWrapper = ref(null);
const { customerModalOpen, openCustomerModal, onCustomerCreated } = usePosCustomerBridge({
    props,
    form,
    toast,
});

// --- Sale submission + receipt confirmation ---------------------------
const { receiptOpen, receipt, completeSale, applyPendingReceipt, closeReceipt } = usePosCheckout({
    form,
    totals,
    cashReceived,
    resolvedPaymentMode,
    roundOffEnabled,
    searchQuery,
    syncActiveCartFromForm,
    persistCartsNow,
    withBranch,
    // After a sale the next bill starts on the cashier's remembered type, not
    // the one the page loaded with (form.reset() restores page-load defaults).
    freshInvoiceType: () => nextBillInvoiceType(form.customer_id),
});

// --- Estimate: the bill this cart would become, previewed without posting ---
const { estimateOpen, estimateUrl, estimateHtml, estimateLoading, openEstimate, closeEstimate } = usePosEstimate({
    form,
    totals,
    previewError,
    resolvedPaymentMode,
    roundOffEnabled,
    toast,
});

/** Plain-words reason Complete sale is disabled, or '' when it can proceed. */
const submitBlockedReason = computed(() => {
    // Read-only outranks everything else: no change to the cart can lift it.
    if (isReadOnly.value) return t('This account is read-only, so sales cannot be completed. Contact support to renew.');
    if (activeInvoiceType.value === 'abbreviated' && totals.value && compareMoney(totals.value.total, '10000.00') > 0) {
        return t('ABIT bills cannot exceed NPR 10,000.00 per IRD regulations. Please switch to TAX invoice.');
    }
    if (form.processing) return '';
    if (!hasOpenFiscalYear.value) return t('No open fiscal year. Set up a fiscal year before completing sales.');
    if (!can('sales.create')) return t('Your role cannot post sales. Ask the owner for the Create sales permission.');
    if (form.lines.length === 0) return t('Add at least one item to the cart to complete the sale.');
    if (!form.customer_id) return t('Select a customer to complete the sale.');
    if (!form.date) return t('Choose a sale date in the top bar.');
    if (!totals.value) return previewError.value ?? t('Fix the highlighted line details to see the total.');

    const mode = resolvedPaymentMode.value;
    if ((mode === 'bank' || mode === 'partial') && !form.bank_account_id) return t('Select a bank account for the bank payment.');
    if (mode === 'partial' && !paymentBalanced.value) return t('Cash plus bank must equal the total due exactly.');

    return '';
});

const canSubmit = computed(() => {
    if (!hasOpenFiscalYear.value || !can('sales.create')) return false;
    if (form.processing || !form.customer_id || !form.date || form.lines.length === 0) return false;
    if (!totals.value) return false;
    if (activeInvoiceType.value === 'abbreviated' && compareMoney(totals.value.total, '10000.00') > 0) return false;

    const mode = resolvedPaymentMode.value;
    if ((mode === 'bank' || mode === 'partial') && !form.bank_account_id) return false;
    if (mode === 'partial' && !paymentBalanced.value) return false;

    return true;
});

// --- Keyboard shortcuts ----------------------------------------------------
// Global while this page is mounted; see usePosShortcuts for the F-key scheme.
const { shortcutsOpen, shortcutList, attachShortcuts, detachShortcuts } = usePosShortcuts({
    blockingModals: [customerModalOpen, receiptOpen, splitModalOpen, mergeModalOpen, estimateOpen],
    searchFieldWrapper,
    barcodeFieldWrapper,
    customerFieldWrapper,
    canSubmit,
    completeSale,
    holdCarts,
});

// Re-pulls items/stock/customers on focus and every minute; never mid-sale.
usePosRefresh({ blockers: [() => form.processing, receiptOpen, customerModalOpen] });

// --- Focus mode / full screen ------------------------------------------------
// `layoutChrome.fullscreen` (hides Day Khata's own sidebar and top navbar so
// the POS content fills the whole viewport, closest this Inertia-page-
// inside-AppLayout setup can get to the legacy POS's dedicated full-viewport
// app shell) is ON by default for the whole time this page is mounted - the
// point is a viewport-locked terminal, not something the cashier opts into
// every visit. The Maximize2/Minimize2 button is a separate, purely optional
// layer on top: the real browser Fullscreen API, best-effort (some embedding
// contexts reject it, which is fine, chrome-hiding above already applies
// either way) - `isFullscreen` only tracks *that*, not the sidebar/navbar.
const isFullscreen = ref(false);

function toggleFullscreen() {
    isFullscreen.value = !isFullscreen.value;

    if (isFullscreen.value) {
        document.documentElement.requestFullscreen?.().catch(() => {
            // Fullscreen API unavailable/denied - not fatal, the sidebar/navbar
            // stay hidden regardless via layoutChrome.fullscreen above.
        });
    } else if (document.fullscreenElement) {
        document.exitFullscreen?.();
    }
}

function onFullscreenChange() {
    if (!document.fullscreenElement) isFullscreen.value = false;
}

onMounted(() => {
    layoutChrome.fullscreen = true;
    // Legacy's #npos is a true height:100vh, zero-padding terminal - AppLayout
    // otherwise always keeps some padding on <main>, even in fullscreen mode.
    layoutChrome.padded = false;
    restoreCartsFromStorage();
    revalidateAndTell();
    applyPendingReceipt();
    attachShortcuts();
    document.addEventListener('fullscreenchange', onFullscreenChange);
});

onUnmounted(() => {
    detachShortcuts();
    document.removeEventListener('fullscreenchange', onFullscreenChange);
    // AppLayout is now a persistent layout (stays mounted across
    // navigations), so its fullscreen flag must be reset explicitly on the
    // way out - otherwise leaving POS while in focus mode would leave the
    // next page's sidebar/navbar hidden too.
    layoutChrome.fullscreen = false;
    layoutChrome.padded = true;
});
</script>

<template>
    <div class="pos-root flex h-full min-h-0 flex-col overflow-y-auto lg:overflow-hidden">
        <PosTopBar
            v-model:date="form.date"
            :company-name="companyName"
            :branch-name="branchName"
            :current-fiscal-year="currentFiscalYear"
            :is-pan-invoice="isPanInvoice"
            :active-invoice-type="activeInvoiceType"
            :can-toggle-invoice-type="canToggleInvoiceType"
            :is-fullscreen="isFullscreen"
            @set-invoice-type="setInvoiceType"
            :carts="carts"
            :active-cart-index="activeCartIndex"
            :cart-label="cartLabel"
            :cart-line-count="cartLineCount"
            @open-shortcuts="shortcutsOpen = true"
            @toggle-fullscreen="toggleFullscreen"
            @switch-cart="switchToCart"
            @close-cart="confirmCloseCart"
            @open-merge="openMergeModal"
            @add-cart="addCart"
            @scroller="setCartTabsScroller"
        />

        <div class="pos-body flex min-h-0 flex-1 flex-col gap-3 lg:flex-row lg:gap-0">
            <PosProductPanel
                v-model:search-query="searchQuery"
                v-model:barcode-query="barcodeQuery"
                :active-category-id="activeCategoryId"
                :categories="categories"
                :filtered-items="filteredItems"
                :visible-items="visibleItems"
                :tile-cap="ITEM_TILE_CAP"
                :lines="form.lines"
                :is-out-of-stock="isOutOfStock"
                :block-out-of-stock="stockBlocksSale"
                @select-category="selectCategory"
                @search-keydown="onSearchKeydown"
                @barcode-submit="onBarcodeSubmit"
                @add-item="addToCart"
                @search-wrapper="setSearchFieldWrapper"
                @barcode-wrapper="setBarcodeFieldWrapper"
            />

            <!-- RIGHT - cart & checkout -->
            <div class="pos-right flex min-w-0 shrink-0 flex-col gap-3 p-3 lg:h-full lg:min-h-0 lg:shrink lg:overflow-y-auto">
                <PosCartPanel
                    :form="form"
                    :customer-options="customerOptions"
                    :items-by-id="itemsById"
                    :is-rate-missing="isRateMissing"
                    @new-customer="openCustomerModal"
                    @estimate="openEstimate"
                    @clear-cart="clearCart"
                    @remove-line="removeLine"
                    @increment-qty="incrementQty"
                    @decrement-qty="decrementQty"
                    @warn-overstock="warnIfOverstock"
                    @toggle-discount-type="toggleLineDiscountType"
                    @split-line="openSplitModal"
                    @customer-wrapper="setCustomerFieldWrapper"
                />

                <PosPaymentPanel
                    v-model:branch-id="branchId"
                    :branch-options="branchOptions"
                    :form="form"
                    :totals="totals"
                    :preview-error="previewError"
                    :settlement-due="settlementDue"
                    :resolved-payment-mode="resolvedPaymentMode"
                    :payment-balanced="paymentBalanced"
                    :show-bank-account-field="showBankAccountField"
                    :has-due="hasDue"
                    :has-change="hasChange"
                    :due-amount="dueAmount"
                    :change-amount="changeAmount"
                    :bank-account-options="bankAccountOptions"
                    :tds-account-options="tdsAccountOptions"
                    :store-options="storeOptions"
                    :submit-blocked-reason="submitBlockedReason"
                    :can-submit="canSubmit"
                    :round-off-enabled="roundOffEnabled"
                    :round-off-precision="roundOffPrecision"
                    :total-before-round-off="totalBeforeRoundOff"
                    @quick-pay-full-cash="quickPayFullCash"
                    @quick-pay-full-bank="quickPayFullBank"
                    @quick-pay-reset="quickPayReset"
                    @toggle-header-discount-type="toggleHeaderDiscountType"
                    @hold="holdCarts"
                    @complete="completeSale"
                />
            </div>
        </div>

        <PosCustomerModal v-model:open="customerModalOpen" :areas="areas" @created="onCustomerCreated" />

        <PosSplitModal
            v-model:quantity="splitQuantity"
            :open="splitModalOpen"
            :line-index="splitLineIndex"
            :lines="form.lines"
            :items-by-id="itemsById"
            @close="closeSplitModal"
            @confirm="confirmSplit"
        />

        <PosMergeModal
            :open="mergeModalOpen"
            :carts="carts"
            :active-cart-index="activeCartIndex"
            :cart-label="cartLabel"
            :cart-line-count="cartLineCount"
            @close="closeMergeModal"
            @merge="mergeCartInto"
        />

        <PosReceiptModal :open="receiptOpen" :receipt="receipt" @close="closeReceipt" />

        <PosEstimateModal :open="estimateOpen" :url="estimateUrl" :html="estimateHtml" :loading="estimateLoading" @close="closeEstimate" />

        <PosShortcutsModal v-model:open="shortcutsOpen" :shortcut-list="shortcutList" />
    </div>
</template>

<style scoped>
/*
 * Legacy's dedicated pos-modules CSS (styles-layout.blade.php,
 * styles-components.blade.php) is fully separate from the rest of its app -
 * mirrored here as scoped, POS-only CSS rather than new shared UI-kit
 * variants, for the same reason: this screen's density/sizing needs
 * (52px top bar, 60/40 split, 34px qty-stepper buttons) don't belong on
 * Button/Input/Card everywhere else in the app. Colors reuse the app's
 * existing --color-* tokens (already close to legacy's palette); all
 * border-radius stays 0 to match the app-wide square design.
 */

.pos-root {
    height: 100%;
}

.pos-body {
    overflow: hidden;
}

.pos-right {
    background: var(--color-bg-subtle);
}

@media (min-width: 1024px) {
    .pos-right {
        width: 40%;
    }
}
</style>
