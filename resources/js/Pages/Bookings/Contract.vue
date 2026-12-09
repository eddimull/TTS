<template>
  <div class="max-w-7xl mx-auto px-4 py-8">
    <ContractNone
      v-if="booking.contract_option === 'none'"
      class="mb-8"
    />
    <ContractExternal
      v-if="booking.contract_option === 'external' && booking.status !== 'confirmed'"
      :booking="booking"
      class="mb-8"
    />
    
    <ContractEditor
      v-if="booking.contract_option === 'default' && booking.status !== 'confirmed' && booking.status !== 'pending'" 
      :booking="booking"
      :band="band"
      class="mb-8"
    />

    <div
      v-if="(booking.status === 'confirmed' || booking.status === 'pending') && (booking.contract_option === 'default' || booking.contract_option === 'external')"
      class="space-y-6"
    >
      <p
        v-if="booking.status === 'confirmed' && booking.contract_option === 'default'"
        class="text-xl text-center text-gray-700 font-semibold bg-yellow-100 py-3 px-4 rounded-lg shadow-sm"
      >
        This contract is confirmed. The contract is no longer editable.
      </p>
      <p
        v-if="booking.status === 'confirmed' && booking.contract_option === 'external'"
        class="text-xl text-center text-gray-700 font-semibold bg-yellow-100 py-3 px-4 rounded-lg shadow-sm"
      >
        This contract is confirmed and was created externally. The contract is no longer editable.
      </p>
      <div
        v-if="canAmendSigned"
        class="bg-white dark:bg-slate-700 rounded-lg shadow-md overflow-hidden"
        data-testid="amendments-panel"
      >
        <div class="flex items-center justify-between bg-gray-100 dark:bg-slate-700 px-4 py-2 border-b">
          <h2 class="text-lg font-semibold">
            Amendments
          </h2>
          <button
            data-testid="new-amendment"
            type="button"
            class="inline-flex items-center px-3 py-1.5 bg-blue-600 hover:bg-blue-700 disabled:opacity-50 text-white text-sm font-semibold rounded-md"
            :disabled="hasOpenAmendment"
            :title="hasOpenAmendment ? 'An amendment is already out for signature' : ''"
            @click="showAmendDialog = true"
          >
            New amendment
          </button>
        </div>
        <div class="p-4">
          <p
            v-if="!amendments.length"
            class="text-sm text-gray-600 dark:text-gray-300"
          >
            Need to change the time or price after the client signed? Send an
            amendment: the client signs just the changes, and the booking
            updates once they've signed.
          </p>
          <ul
            v-else
            class="divide-y divide-gray-200 dark:divide-slate-600"
          >
            <li
              v-for="amendment in amendments"
              :key="amendment.id"
              class="py-3 flex flex-col sm:flex-row sm:items-start sm:justify-between gap-2"
              :data-testid="`amendment-${amendment.id}`"
            >
              <div>
                <div class="font-semibold">
                  {{ amendment.title }}
                  <span
                    class="ml-2 text-xs font-medium px-2 py-0.5 rounded-full"
                    :class="statusClass(amendment.status)"
                  >{{ statusLabel(amendment.status) }}</span>
                </div>
                <ul class="text-sm text-gray-700 dark:text-gray-200 list-disc pl-5 mt-1">
                  <li
                    v-for="line in amendment.summary"
                    :key="line"
                  >
                    {{ line }}
                  </li>
                  <li v-if="amendment.note">
                    Additional terms: {{ amendment.note }}
                  </li>
                </ul>
              </div>
              <div class="flex gap-2 shrink-0">
                <a
                  v-if="amendment.has_pdf"
                  :href="route('View Contract Amendment', { band: booking.band_id, booking: booking.id, contractAmendment: amendment.id })"
                  target="_blank"
                  class="text-sm text-blue-600 hover:underline"
                >View PDF</a>
                <button
                  v-if="amendment.status === 'sent' || amendment.status === 'draft'"
                  type="button"
                  :data-testid="`cancel-amendment-${amendment.id}`"
                  class="text-sm text-red-600 hover:underline"
                  @click="cancelAmendment(amendment)"
                >
                  Cancel
                </button>
              </div>
            </li>
          </ul>
        </div>
      </div>
      <AmendSignedContractDialog
        v-if="canAmendSigned"
        v-model:show="showAmendDialog"
        :booking="booking"
        :events="amendmentEvents"
        :contacts="booking.contacts || []"
      />
      <div
        v-if="booking.status === 'pending'"
        class="text-center bg-blue-100 py-3 px-4 rounded-lg shadow-sm space-y-3"
      >
        <p class="text-xl text-gray-700 font-semibold">
          This contract is pending. The contract is no longer editable.
        </p>
        <button
          v-if="booking.contract_option === 'default'"
          data-testid="amend-contract"
          type="button"
          class="inline-flex items-center px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold rounded-md"
          @click="amendContract"
        >
          Amend contract
        </button>
      </div>
      <div class="grid gap-6 lg:grid-cols-3">
        <div
          class="bg-white dark:bg-slate-700 rounded-lg shadow-md overflow-hidden"
          :class="[booking.contract_option === 'default' ? 'lg:col-span-2' : 'lg:col-span-3']"
        >
          <h2 class="text-lg font-semibold bg-gray-100 dark:bg-slate-700 px-4 py-2 border-b">
            Contract Preview
          </h2>
          <iframe
            v-if="booking.contract?.asset_url"
            :src="route('View Booking Contract', { band: booking.band_id, booking: booking.id })"
            width="100%"
            height="800px"
            class="border-0"
          />
        </div>
        <div
          v-if="booking.contract_option === 'default'"
          class="bg-white dark:bg-slate-700 rounded-lg shadow-md overflow-hidden"
        >
          <h2 class="text-lg font-semibold bg-gray-100 dark:bg-slate-700 px-4 py-2 border-b">
            Contract History
          </h2>
          <div
            class="p-4 overflow-y-auto"
            style="height: 800px;"
          >
            <ContractStatus :contract="booking.contract" />
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import AmendSignedContractDialog from './Components/AmendSignedContractDialog.vue'
import BookingLayout from './Layout/BookingLayout.vue'
import ContractEditor from './Components/ContractEditor.vue'
import ContractNone from './Components/ContractNone.vue';
import ContractExternal from './Components/ContractExternal.vue';
import ContractStatus from './Components/ContractStatus.vue';
import { useBandRealtime } from '@/composables/useBandRealtime'

defineOptions({
  layout: BookingLayout,
})

const props = defineProps({
  booking: Object,
  band: Object,
  amendments: { type: Array, default: () => [] },
  amendmentEvents: { type: Array, default: () => [] },
})

useBandRealtime(props.band.id, {
  bookings: { props: ['booking', 'amendments', 'amendmentEvents'], when: (p) => p.id === props.booking.id },
})

const showAmendDialog = ref(false)

const canAmendSigned = computed(() =>
  props.booking.status === 'confirmed' && props.booking.contract?.status === 'completed'
)

const hasOpenAmendment = computed(() =>
  props.amendments.some((a) => a.status === 'sent' || a.status === 'draft')
)

const statusLabel = (status) => ({
  draft: 'Preparing',
  sent: 'Awaiting signature',
  completed: 'Signed',
  cancelled: 'Cancelled',
}[status] ?? status)

const statusClass = (status) => ({
  sent: 'bg-blue-100 text-blue-800',
  completed: 'bg-emerald-100 text-emerald-800',
  cancelled: 'bg-gray-200 text-gray-700',
}[status] ?? 'bg-gray-100 text-gray-700')

const cancelAmendment = (amendment) => {
  if (!window.confirm(`Cancel ${amendment.title}? The client will no longer be able to sign it.`)) {
    return
  }
  router.post(route('Cancel Contract Amendment', {
    band: props.booking.band_id,
    booking: props.booking.id,
    contractAmendment: amendment.id,
  }), {}, { preserveScroll: true })
}

const amendContract = () => {
  if (!window.confirm(
    'This voids the contract that is out for signature. ' +
    'You will be able to edit the terms and resend it.'
  )) {
    return;
  }
  router.post(route('Amend Booking Contract', {
    band: props.booking.band_id,
    booking: props.booking.id,
  }));
}
</script>