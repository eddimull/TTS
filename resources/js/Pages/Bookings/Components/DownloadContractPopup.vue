<template>
    <Dialog
        v-model:visible="isVisible"
        modal
        header="Download Contract"
        :style="{ width: '32rem', 'max-width': '100vw' }"
    >
        <label
            class="block text-sm font-medium mb-1 text-surface-900 dark:text-surface-100"
            >Who signs:</label
        >
        <p class="text-xs text-surface-500 dark:text-surface-400 mb-2">
            The PDF gets a signature block for each signer, the same as
            when you send it.
        </p>
        <Listbox
            v-model="selectedSignerIds"
            multiple
            data-testid="download-signer-listbox"
            class="w-full border rounded-lg border-surface-300 dark:border-surface-600 bg-white dark:bg-surface-800 text-surface-900 dark:text-surface-100"
            :options="contacts"
            optionLabel="name"
            optionValue="id"
        >
            <template #option="slotProps">
                <div class="flex items-center p-2">
                    <span class="mr-2">{{ slotProps.option.name }}</span>
                    <span
                        v-if="slotProps.option.email"
                        class="text-sm text-surface-500 dark:text-surface-400"
                    >
                        ({{ slotProps.option.email }})
                    </span>
                </div>
            </template>
        </Listbox>
        <div class="flex pt-6 justify-between">
            <Button
                label="Cancel"
                severity="secondary"
                icon="pi pi-times"
                @click="isVisible = false"
            />
            <Button
                label="Download"
                icon="pi pi-download"
                data-testid="download-confirm"
                :disabled="!selectedSignerIds.length"
                @click="confirm"
            />
        </div>
    </Dialog>
</template>

<script setup>
import { ref, computed, watch } from "vue";
import Dialog from "primevue/dialog";
import Button from "primevue/button";
import Listbox from "primevue/listbox";

const props = defineProps({
    show: Boolean,
    contacts: { type: Array, default: () => [] },
});

const emit = defineEmits(["update:show", "confirm"]);

const selectedSignerIds = ref([]);

const isVisible = computed({
    get: () => props.show,
    set: (value) => emit("update:show", value),
});

// Default to the first contact: that is who the contract names when no
// signer is chosen.
watch(
    () => props.show,
    (shown) => {
        if (shown) {
            selectedSignerIds.value = props.contacts.length
                ? [props.contacts[0].id]
                : [];
        }
    },
    { immediate: true }
);

const confirm = () => {
    emit("confirm", [...selectedSignerIds.value]);
    isVisible.value = false;
};

defineExpose({ selectedSignerIds, confirm });
</script>
