import { computed, nextTick, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { findCreatedByName } from '@/lib/formModal';

// --- Inline "+ New customer" & "+ New item" ----------------------------
// Same pattern as QuickAddModal / AreaSelect: the post carries `quick_add`,
// so CustomerController / ItemController::store() redirect back to /sales
// instead of their own index. With preserveState the Sales page (and this
// open, unsaved sale form inside it) stays mounted while its props reload
// with the new row, which is then picked out by name once the props have
// flowed down (next tick). Sales/Index.vue toasts the "... added." flash.
// Validation errors land on the modal's own form; it closes only on success.

export function useSaleCreateCustomer(form, props, { stageItem } = {}) {
    const customerModalOpen = ref(false);
    const customerForm = useForm({ name: '', mobile_no: '', tpin: '', area_id: null });

    function openCustomerModal() {
        customerForm.reset();
        customerForm.clearErrors();
        customerModalOpen.value = true;
    }

    function closeCustomerModal() {
        customerModalOpen.value = false;
        customerForm.reset();
        customerForm.clearErrors();
    }

    function submitCustomer() {
        if (customerForm.processing) {
            return;
        }

        const name = customerForm.name;

        customerForm.transform((data) => ({ ...data, quick_add: true })).post('/customers', {
            preserveState: true,
            preserveScroll: true,
            onSuccess: async () => {
                closeCustomerModal();
                await nextTick();
                const match = findCreatedByName(props.customers, name);
                if (match) form.customer_id = match.id;
            },
        });
    }

    const itemModalOpen = ref(false);
    const itemForm = useForm({ item_category_id: null, name: '', unit: '', purchase_rate: '', sale_rate: '', is_vatable: false });
    const itemCategoryOptions = computed(() => (props.itemCategories ?? []).map((c) => ({ value: c.id, label: c.name })));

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
            is_vatable: !!data.is_vatable,
            quick_add: true,
        })).post('/items', {
            preserveState: true,
            preserveScroll: true,
            onSuccess: async () => {
                closeItemModal();
                await nextTick();
                // Matched case-insensitively, like ItemController::uniqueNameRule().
                // The new item lands in the "Add item" row, ready for its quantity.
                const match = findCreatedByName(props.items, name);
                if (match && stageItem) stageItem(match.id);
            },
        });
    }

    return {
        customerModalOpen,
        customerForm,
        openCustomerModal,
        closeCustomerModal,
        submitCustomer,
        itemModalOpen,
        itemForm,
        itemCategoryOptions,
        openItemModal,
        closeItemModal,
        submitItem,
    };
}
