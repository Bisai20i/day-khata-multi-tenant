<script setup>
import Card from '@/components/ui/Card.vue';
import CheckboxField from '@/components/ui/CheckboxField.vue';
import Input from '@/components/ui/Input.vue';
import Label from '@/components/ui/Label.vue';

/**
 * IRD CBMS connection for the tenant settings form (SuperAdmin only - this page
 * lives in the central app). The three fields are bound to the parent form's
 * `cbms_enabled`, `cbms_username` and `cbms_password` and saved with the main
 * "Save changes". The stored password is never sent to the browser: the input is
 * write-only, and a blank value keeps the saved one (`hasPassword` drives the hint).
 */
defineProps({
    enabled: { type: Boolean, default: false },
    username: { type: String, default: '' },
    password: { type: String, default: '' },
    hasPassword: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
});

const emit = defineEmits(['update:enabled', 'update:username', 'update:password']);
</script>

<template>
    <Card variant="panel" title="IRD CBMS connection" class="bg-bg-surface p-4 sm:p-5">
        <div class="flex flex-col gap-4">
            <p class="text-sm text-text-muted">
                Links this company to IRD's CBMS so its invoices can be reported. It needs the seller PAN
                (the company PAN/VAT number on the Company info tab) and IRD e-billing mode switched on.
            </p>

            <div>
                <CheckboxField
                    id="cbms_enabled"
                    label="Enable CBMS reporting"
                    :model-value="enabled"
                    :hint-as-tooltip="false"
                    hint="Turn on only after the company has CBMS credentials from IRD."
                    @update:model-value="emit('update:enabled', $event)"
                />
                <p v-if="errors.cbms_enabled" class="mt-1 text-sm text-danger">{{ errors.cbms_enabled }}</p>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <Label for="cbms_username" class="mb-1">CBMS username</Label>
                    <Input
                        id="cbms_username"
                        :model-value="username"
                        type="text"
                        autocomplete="off"
                        @update:model-value="emit('update:username', $event)"
                    />
                    <p v-if="errors.cbms_username" class="mt-1 text-sm text-danger">{{ errors.cbms_username }}</p>
                </div>
                <div>
                    <Label for="cbms_password" class="mb-1">CBMS password</Label>
                    <Input
                        id="cbms_password"
                        :model-value="password"
                        type="password"
                        autocomplete="new-password"
                        @update:model-value="emit('update:password', $event)"
                    />
                    <p v-if="hasPassword" class="mt-1 text-xs text-text-muted">
                        Password saved - leave blank to keep
                    </p>
                    <p v-if="errors.cbms_password" class="mt-1 text-sm text-danger">{{ errors.cbms_password }}</p>
                </div>
            </div>
        </div>
    </Card>
</template>
