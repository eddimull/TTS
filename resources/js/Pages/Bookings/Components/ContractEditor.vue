<template>
    <div class="contract-editor">
        <EditableContractWYSIWYG
            :initial-terms="terms"
            :booking="booking"
            :band="band"
            :buyer-name-override="buyerNameOverride"
            :balance-due-days="balanceDueDays"
            @update:terms="updateTerms"
            @update:buyer-name-override="updateBuyerNameOverride"
            @update:balance-due-days="updateBalanceDueDays"
            @generate-pdf="generatePDF"
            @save="saveContract"
            @send-contract="showSendContractPopup"
        />

        <DownloadContractPopup
            v-model:show="showDownloadDialog"
            :contacts="booking.contacts"
            @confirm="downloadPDF"
        />

        <SendContractPopup
            v-model:show="showDialog"
            :contacts="booking.contacts"
            @cancel="cancelSendContract"
            @confirm="confirmSendContract"
        />
    </div>
</template>

<script setup>
import { router } from "@inertiajs/vue3";
import { ref, onMounted } from "vue";
import "jspdf-autotable";
import EditableContractWYSIWYG from "./EditableContractWYSIWYG.vue";
import SendContractPopup from "./SendContractPopup.vue";
import DownloadContractPopup from "./DownloadContractPopup.vue";
import InitialTerms from "./InitialTerms.json";

const props = defineProps({
    booking: Object,
    band: Object,
});

const terms = props.booking?.contract?.custom_terms
    ? ref(props.booking?.contract?.custom_terms)
    : ref(InitialTerms);
const unsavedChanges = ref(false);
const showDialog = ref(false);
const showDownloadDialog = ref(false);
const buyerNameOverride = ref(props.booking?.contract?.buyer_name_override ?? '');
const balanceDueDays = ref(props.booking?.contract?.balance_due_days ?? null);

const updateTerms = (newTerms) => {
    terms.value = newTerms;
    unsavedChanges.value = true;
};

const updateBuyerNameOverride = (value) => {
    buyerNameOverride.value = value;
    unsavedChanges.value = true;
};

const updateBalanceDueDays = (value) => {
    balanceDueDays.value = value;
    unsavedChanges.value = true;
};

// Resolves once the save request has finished, to true only if it saved, so
// a download or send that follows it never uses the old terms.
const saveContract = () =>
    new Promise((resolve) => {
        let saved = false;
        router.post(
            route("Update Booking Contract", {
                band: props.band.id,
                booking: props.booking.id,
            }),
            {
                custom_terms: terms.value,
                buyer_name_override: buyerNameOverride.value,
                balance_due_days: balanceDueDays.value,
            },
            {
                preserveState: true,
                preserveScroll: true,
                onSuccess: () => {
                    saved = true;
                    unsavedChanges.value = false;
                },
                // Also runs after a validation error or a cancelled visit.
                onFinish: () => resolve(saved),
            }
        );
    });

// With more than one contact, ask who signs so the PDF carries their
// signature blocks; otherwise the contract names the only contact.
const generatePDF = () => {
    if ((props.booking.contacts?.length ?? 0) > 1) {
        showDownloadDialog.value = true;
        return;
    }
    downloadPDF([]);
};

const downloadPDF = async (signerIds) => {
    if (unsavedChanges.value && !(await saveContract())) {
        return;
    }
    window.location.href = route("Download Booking Contract", {
        band: props.band.id,
        booking: props.booking.id,
        ...(signerIds.length ? { signer_ids: signerIds } : {}),
    });
};

// Navigation guard
router.on("before", (event) => {
    if (
        event.detail.visit.method === "get" &&
        unsavedChanges.value &&
        !window.confirm(
            "You have unsaved changes. Do you really want to leave?"
        )
    ) {
        event.preventDefault();
    }
});

const showSendContractPopup = () => {
    showDialog.value = true;
};

const cancelSendContract = () => {
    showDialog.value = false;
};

const confirmSendContract = async (contacts) => {
    if (!(await saveContract())) {
        // Close so the popup isn't left "Sending..."; the save's errors show
        // on the editor.
        showDialog.value = false;
        return;
    }
    router.post(
        route("Send Booking Contract", {
            band: props.band.id,
            booking: props.booking.id,
        }),
        contacts,
        {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                showDialog.value = false;
            },
        }
    );
};
</script>
