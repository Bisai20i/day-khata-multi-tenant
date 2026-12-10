import { computed, nextTick, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { findCreatedByName } from '@/lib/formModal';

// --- Inline "+ New supplier" / "quick add item" (item 9) ----------------
// Mirrors useSaleCreateCustomer(): the post carries `quick_add`, so
// SupplierController / ItemController::store() redirect back to /purchases
// instead of their own index. With preserveState the Purchases page (and
// this open, unsaved purchase form inside it) stays mounted while its props
// reload with the new row, which is then picked out by name once the props
// have flowed down (next tick). Purchases/Index.vue toasts the flash.
// Validation errors land on the modal's own form; it closes only on success.

/**
 * @param {object} form the purchase useForm()
 * @param {object} props Create.vue's props (suppliers, items, itemCategories)
 * @param {{ selectSupplier: Function, stageItem: Function }} actions
 */
export function usePurchaseCreateQuickAdd(form, props, { selectSupplier, stageItem }) {
    const supplierModalOpen = ref(false);
    const supplierForm = useForm({ name: '', mobile_no: '', tpin: '', area_id: null });

    function openSupplierModal() {
        supplierForm.reset();
        supplierForm.clearErrors();
        supplierModalOpen.value = true;
    }

    function closeSupplierModal() {
        supplierModalOpen.value = false;
        supplierForm.reset();
        supplierForm.clearErrors();
    }

    function submitSupplier() {
        if (supplierForm.processing) {
            return;
        }

        const name = supplierForm.name;

        supplierForm.transform((data) => ({ ...data, quick_add: true })).post('/suppliers', {
            preserveState: true,
            preserveScroll: true,
            onSuccess: async () => {
                closeSupplierModal();
                await nextTick();
                const match = findCreatedByName(props.suppliers, name);
                if (match) selectSupplier(match.id);
            },
        });
    }

    const itemModalOpen = ref(false);
    const itemForm = useForm({ item_category_id: null, name: '', unit: '', purchase_rate: '', sale_rate: '', is_vatable: false });
    const itemCategoryOptions = computed(() => props.itemCategories.map((c) => ({ value: c.id, label: c.name })));

    function openItemModal() {
        itemForm.reset();
        itemForm.clearErrors();
        itemModalOpen.value = true;
    }

    function closeItemModal() {
        itemModalOpen.value = false;
        itemForm.reset();
        itemForm.clearErrors();
    }

    function submitItem() {
        if (itemForm.processing) {
            return;
        }

        const name = itemForm.name;

        itemForm.transform((data) => ({
            ...data,
            purchase_rate: data.purchase_rate === '' ? null : data.purchase_rate,
            sale_rate: data.sale_rate === '' ? null : data.sale_rate,
            quick_add: true,
        })).post('/items', {
            preserveState: true,
            preserveScroll: true,
            onSuccess: async () => {
                closeItemModal();
                await nextTick();
                // Matched case-insensitively, like ItemController::uniqueNameRule()
                // (item 6). The new item lands in the "Add item" row, ready for
                // its quantity - not straight on the bill.
                const match = findCreatedByName(props.items, name);
                if (match) stageItem(match.id);
            },
        });
    }

    return {
        supplierModalOpen,
        supplierForm,
        openSupplierModal,
        closeSupplierModal,
        submitSupplier,
        itemModalOpen,
        itemForm,
        itemCategoryOptions,
        openItemModal,
        closeItemModal,
        submitItem,
    };
}
