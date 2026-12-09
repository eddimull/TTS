<template>
  <Dialog
    v-model:visible="isVisible"
    modal
    header="Amend signed contract"
    :style="{ width: '40rem', 'max-width': '100vw' }"
  >
    <p class="text-sm text-gray-600 dark:text-gray-300 mb-4">
      The signed contract stays as it is. The client signs a short amendment
      listing only these changes, and the booking updates once every signer
      has signed it.
    </p>

    <div class="space-y-5">
      <section v-if="form.events.length">
        <h3 class="text-sm font-semibold text-gray-800 dark:text-gray-100 mb-2">
          Performance times
        </h3>
        <div
          v-for="event in form.events"
          :key="event.id"
          class="mb-3 rounded-md border border-gray-200 dark:border-slate-600 p-3"
        >
          <div class="text-sm font-medium text-gray-700 dark:text-gray-200 mb-2">
            {{ eventLabel(event) }}
          </div>
          <div class="grid grid-cols-2 gap-3">
            <label class="text-xs text-gray-600 dark:text-gray-300">
              Start
              <input
                v-model="event.start_time"
                :data-testid="`amend-start-${event.id}`"
                type="time"
                class="mt-1 block w-full rounded-md border-gray-300 dark:bg-slate-700 dark:text-gray-50 text-sm"
              >
            </label>
            <label class="text-xs text-gray-600 dark:text-gray-300">
              End
              <input
                v-model="event.end_time"
                :data-testid="`amend-end-${event.id}`"
                type="time"
                class="mt-1 block w-full rounded-md border-gray-300 dark:bg-slate-700 dark:text-gray-50 text-sm"
              >
            </label>
          </div>
        </div>
      </section>

      <section>
        <label
          for="amend-price"
          class="block text-sm font-semibold text-gray-800 dark:text-gray-100"
        >
          Total price
        </label>
        <div class="mt-1 flex items-center gap-2">
          <span class="text-gray-500">$</span>
          <input
            id="amend-price"
            v-model="form.price"
            data-testid="amend-price"
            type="number"
            min="0"
            step="0.01"
            class="block w-full rounded-md border-gray-300 dark:bg-slate-700 dark:text-gray-50 text-sm"
          >
        </div>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
          Currently {{ money(currentPrice) }}. The deposit already agreed stays the same.
        </p>
      </section>

      <section>
        <label
          for="amend-note"
          class="block text-sm font-semibold text-gray-800 dark:text-gray-100"
        >
          Additional terms <span class="font-normal text-gray-500">(optional)</span>
        </label>
        <textarea
          id="amend-note"
          v-model="form.note"
          data-testid="amend-note"
          rows="3"
          maxlength="5000"
          placeholder="e.g. Band will perform an additional 30-minute set."
          class="mt-1 block w-full rounded-md border-gray-300 dark:bg-slate-700 dark:text-gray-50 text-sm"
        />
      </section>

      <section>
        <h3 class="text-sm font-semibold text-gray-800 dark:text-gray-100 mb-1">
          Who signs
        </h3>
        <Listbox
          v-model="form.signerIds"
          multiple
          data-testid="amend-signers"
          :options="contacts"
          option-label="name"
          option-value="id"
          class="w-full"
        >
          <template #option="slotProps">
            <span class="mr-2">{{ slotProps.option.name }}</span>
            <span class="text-sm text-gray-500">({{ slotProps.option.email }})</span>
          </template>
        </Listbox>
        <template v-if="ccOptions.length">
          <h3 class="text-sm font-semibold text-gray-800 dark:text-gray-100 mt-3 mb-1">
            CC <span class="font-normal text-gray-500">(optional)</span>
          </h3>
          <Listbox
            v-model="form.ccIds"
            multiple
            :options="ccOptions"
            option-label="name"
            option-value="id"
            class="w-full"
          />
        </template>
      </section>

      <section
        class="rounded-md bg-gray-50 dark:bg-slate-800 p-3 text-sm"
        data-testid="amend-summary"
      >
        <div class="font-semibold mb-1">
          Changes in this amendment
        </div>
        <ul
          v-if="summary.length"
          class="list-disc pl-5 space-y-1"
        >
          <li
            v-for="line in summary"
            :key="line"
          >
            {{ line }}
          </li>
        </ul>
        <p
          v-else
          class="text-gray-500"
        >
          Nothing yet. Change a time or the price, or add terms.
        </p>
      </section>
    </div>

    <template #footer>
      <Button
        label="Cancel"
        severity="secondary"
        :disabled="sending"
        @click="isVisible = false"
      />
      <Button
        data-testid="amend-send"
        :label="sending ? 'Sending…' : 'Send for signature'"
        icon="pi pi-send"
        :disabled="!canSend || sending"
        @click="send"
      />
    </template>
  </Dialog>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import Dialog from 'primevue/dialog'
import Button from 'primevue/button'
import Listbox from 'primevue/listbox'

const props = defineProps({
  show: Boolean,
  booking: { type: Object, required: true },
  events: { type: Array, default: () => [] },
  contacts: { type: Array, default: () => [] },
})

const emit = defineEmits(['update:show'])

const isVisible = computed({
  get: () => props.show,
  set: (value) => emit('update:show', value),
})

const sending = ref(false)
const currentPrice = computed(() => Number(props.booking.price ?? 0))

const form = reactive({
  events: [],
  price: '',
  note: '',
  signerIds: [],
  ccIds: [],
})

const reset = () => {
  form.events = props.events.map((e) => ({ ...e, originalStart: e.start_time, originalEnd: e.end_time }))
  form.price = currentPrice.value.toFixed(2)
  form.note = ''
  form.signerIds = props.contacts.length === 1 ? [props.contacts[0].id] : []
  form.ccIds = []
  sending.value = false
}

watch(() => props.show, (open) => { if (open) reset() }, { immediate: true })

watch(() => form.signerIds, (ids) => {
  form.ccIds = form.ccIds.filter((id) => !ids.includes(id))
})

const ccOptions = computed(() => props.contacts.filter((c) => !form.signerIds.includes(c.id)))

const money = (value) =>
  Number(value).toLocaleString('en-US', { style: 'currency', currency: 'USD' })

const time12 = (hhmm) => {
  if (!hhmm) return 'TBD'
  const [h, m] = hhmm.split(':').map(Number)
  const suffix = h >= 12 ? 'PM' : 'AM'
  return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${suffix}`
}

const eventLabel = (event) => {
  const date = event.date
    ? new Date(`${event.date}T00:00:00`).toLocaleDateString('en-US', { weekday: 'short', month: 'numeric', day: 'numeric', year: 'numeric' })
    : ''
  return [date, event.title].filter(Boolean).join(' – ')
}

const changedEvents = computed(() =>
  form.events.filter((e) =>
    (e.start_time && e.start_time !== e.originalStart) || (e.end_time && e.end_time !== e.originalEnd),
  ),
)

const priceChanged = computed(() =>
  form.price !== '' && Math.round(Number(form.price) * 100) !== Math.round(currentPrice.value * 100),
)

const summary = computed(() => {
  const lines = changedEvents.value.map((e) => {
    const parts = []
    if (e.start_time !== e.originalStart) parts.push(`start ${time12(e.originalStart)} → ${time12(e.start_time)}`)
    if (e.end_time !== e.originalEnd) parts.push(`end ${time12(e.originalEnd)} → ${time12(e.end_time)}`)
    return `${eventLabel(e)}: ${parts.join(', ')}`
  })
  if (priceChanged.value) {
    lines.push(`Price: ${money(currentPrice.value)} → ${money(form.price)}`)
  }
  if (form.note.trim()) {
    lines.push('Additional terms')
  }
  return lines
})

const canSend = computed(() => summary.value.length > 0 && form.signerIds.length > 0)

const send = () => {
  sending.value = true
  router.post(
    route('Store Contract Amendment', { band: props.booking.band_id, booking: props.booking.id }),
    {
      price: priceChanged.value ? form.price : null,
      events: changedEvents.value.map((e) => ({
        id: e.id,
        start_time: e.start_time !== e.originalStart ? e.start_time : null,
        end_time: e.end_time !== e.originalEnd ? e.end_time : null,
      })),
      note: form.note.trim() || null,
      signer_ids: [...form.signerIds],
      cc_ids: [...form.ccIds],
    },
    {
      preserveScroll: true,
      onSuccess: () => { isVisible.value = false },
      onFinish: () => { sending.value = false },
    },
  )
}

defineExpose({ form, summary, canSend, send })
</script>
