<template>
  <div class="editable-contract-wysiwyg">
    <div class="sticky top-[4rem] z-10">
      <Toolbar>
        <template #start>
          <Button
            icon="pi pi-eye"
            :label="editMode ? 'Preview' : 'Edit'"
            :class="{ 'p-button-secondary': !editMode }"
            @click="toggleEditMode"
          />
          <Button
            icon="pi pi-save"
            :label="'Save'"
            class="ml-4"
            @click="$emit('save')"
          />
          <Button
            icon="pi pi-download"
            label="Download PDF"
            class="ml-4"
            @click="$emit('generate-pdf')"
          />
        </template>
        <template #end>
          <Button
            icon="pi pi-send"
            label="Send Contract"
            
            @click="$emit('send-contract')"
          />
        </template>
      </Toolbar>
      <div class="text-gray-400 text-sm font-bold mt-2">
        Last update: {{ booking.contract?.updated_at || 'Never' }}
      </div>
    </div>

    <div class="contract-content mt-4 max-w-4xl mx-auto p-5 border border-gray-300 rounded-lg font-sans">
      <div class="text-center mb-4">
        <img
          :src="band.logo"
          alt="Band Logo"
          class="max-w-[200px] max-h-[100px] mx-auto"
        >
      </div>
      <hr class="mb-4">
      <div class="mb-4">
        <p>
          <strong>{{ band.name }}</strong> (hereinafter referred to as "Artist"), enter into this Agreement
          with <strong>{{ displayBuyerName }}</strong> (hereinafter referred to as "Buyer"), for the engagement of a live musical performance
          (hereinafter referred to as the "Venue"), subject to the following conditions:
        </p>
      </div>
      <div
        v-if="editMode"
        class="mb-4 p-3 border border-dashed border-gray-300 rounded"
      >
        <label for="buyer-name-override" class="block text-sm font-medium mb-1">
          Buyer name override (optional)
        </label>
        <InputText
          id="buyer-name-override"
          v-model="buyerNameLocal"
          class="w-full"
          placeholder="Leave blank to use the signer names"
          @input="emitBuyerNameUpdate"
        />
        <p class="text-xs text-gray-400 mt-1">
          Use when the Buyer is an organization; every signer signs on its behalf.
        </p>
      </div>
      <div class="mb-4">
        <h2 class="text-xl font-bold mb-2">
          Details of engagement:
        </h2>
        <ul class="list-disc pl-5">
          <template v-if="booking.is_multi_event">
            <li>
              <span class="font-bold">Performances:</span>
              <ul class="list-disc pl-5">
                <li
                  v-for="event in sortedEvents"
                  :key="event.id"
                >
                  {{ formatEventDate(event.date) }} —
                  {{ event.title }}
                  <span v-if="event.venue_name"> at {{ event.venue_name }}</span>
                  <span v-if="event.start_time && event.end_time">
                    ({{ formatEventTime(event.start_time) }} – {{ formatEventTime(event.end_time) }})
                  </span>
                </li>
              </ul>
            </li>
            <li><span class="font-bold">Total Performance Length:</span> {{ booking.total_duration }} hours</li>
            <li><span class="font-bold">Sound Check Time:</span> at least 1 hour before each performance</li>
          </template>
          <template v-else>
            <li><span class="font-bold">Date:</span> {{ formattedDate || 'TBD' }}</li>
            <li><span class="font-bold">Performance Length:</span> {{ booking.total_duration }} hours</li>
            <li><span class="font-bold">Sound Check Time:</span> at least 1 hour before performance</li>
            <li><span class="font-bold">Venue:</span> {{ booking.venue_summary || 'TBD' }}</li>
          </template>
          <li>
            <span class="font-bold">Point(s) of Contact:</span>
            <ul class="list-disc pl-5">
              <li
                v-for="contact in booking.contacts"
                :key="contact.email"
              >
                {{ contact.name }} - {{ contact.email }} <span v-if="contact.phonenumber">- {{ contact.phonenumber }}</span>
              </li>
            </ul>
          </li>
        </ul>
      </div>
      <div class="mb-4">
        <h2 class="text-xl font-bold mb-2 uppercase underline">
          Compensation and deposit
        </h2>
        <p class="mb-2">
          Buyer will pay a total of <span class="font-bold">${{ booking.price }}</span> to Artist as compensation for Artist's performance.
        </p>
        <p
          v-if="hasDeposit"
          class="mb-2"
        >
          Buyer will pay a deposit of <span class="font-bold">${{ depositAmount }}</span>, within three weeks of the execution of this Agreement. The deposit
          is non-refundable after execution of this contract. The deposit shall be made payable to <strong>{{ band.name }}</strong> and
          shall be in form of <strong>check, money order, Venmo, cashier's check, invoice, or credit card
            (additional fees may apply)</strong>. If the Buyer pays the Deposit by check, which should be mailed to:
        </p>
        <div
          v-if="hasDeposit"
          class="mb-2"
        >
          <ul>
            <li>{{ band.name }}</li>
            <li>{{ band.address }}</li>
            <li>{{ band.city }}, {{ band.state }} {{ band.zip }}</li>
          </ul>
        </div>
        <p class="mb-2">
          Buyer shall pay the {{ hasDeposit ? 'remaining' : 'full' }} gross compensation of <span class="font-bold">${{ remainingAmount }}</span> {{ dueClause }}.
          <strong v-if="dueDays === 0">Payment shall be made to {{ band.name }} by check, money order, cashier's check, Invoice, Venmo, or credit card
            on the day of the Performance. (Additional fees may apply to credit card payments.)</strong>
          <strong v-else>If Buyer elects to pay via check, money order, or cashier's check,
            payment shall be made to {{ band.name }} and must be received {{ dueClause }}. If Buyer elects to pay via Invoice, Venmo, or credit card,
            payment shall be made to {{ band.name }} {{ dueClause }}. (Additional fees may apply to credit card payments.)</strong> In the event that Buyer requests
          that Artist perform past the end time set forth in this Agreement, and Artist chooses to continue performing, Buyer shall pay Artist <span
            :title="overtimeTitle"
            class="font-bold cursor-help"
          >${{ overtimeRate }}</span> directly for each additional sixty minutes
          of the Performance, limited to one additional hour, payable immediately following the Performance.
        </p>
        <div
          v-if="editMode"
          class="mb-2 p-3 border border-dashed border-gray-300 rounded"
        >
          <label
            for="balance-due-days"
            class="block text-sm font-medium mb-1"
          >
            Balance due (days before the performance)
          </label>
          <InputText
            id="balance-due-days"
            v-model="balanceDueLocal"
            type="number"
            min="0"
            max="365"
            class="w-32"
            :placeholder="String(DEFAULT_BALANCE_DUE_DAYS)"
            data-testid="balance-due-days"
            @input="emitBalanceDueUpdate"
          />
          <p class="text-xs text-gray-400 mt-1">
            Leave blank for the standard {{ DEFAULT_BALANCE_DUE_DAYS }} days. Enter 0 when the Buyer pays on the day of the performance.
            For no deposit, set the booking's deposit to $0.
          </p>
        </div>
      </div>
      <draggable
        v-model="termsLocal"
        item-key="id"
        handle=".drag-handle"
        :disabled="!editMode"
        @change="emitUpdate"
      >
        <template #item="{ element }">
          <div
            class="mb-4 p-2 group"
            :class="{'bg-gray-200': editMode}"
          >
            <div class="flex items-center">
              <span
                v-if="editMode"
                class="drag-handle cursor-move mr-2 opacity-0 group-hover:opacity-100 transition-opacity"
              >☰</span>
              <h3
                v-if="!editMode"
                class="text-xl font-bold mb-2 uppercase underline"
              >
                {{ element.title }}
              </h3>
              <InputText
                v-else
                v-model="element.title"
                class="text-xl font-bold mb-2 w-full"
                placeholder="Section Title"
                @input="emitUpdate"
              />
              <Button
                v-if="editMode"
                icon="pi pi-trash"
                class="p-button-text p-button-danger ml-2 opacity-0 group-hover:opacity-100 transition-opacity"
                @click="removeSection(element.id)"
              />
            </div>
            <p v-if="!editMode">
              {{ element.content }}
            </p>
            <Textarea
              v-else
              v-model="element.content"
              class="w-full"
              :auto-resize="true"
              placeholder="Terms and conditions..."
              @input="emitUpdate"
            />
          </div>
        </template>
      </draggable>
      <Button
        v-if="editMode"
        icon="pi pi-plus"
        label="Add New Section"
        class="mt-4"
        @click="addSection"
      />
      <div
        v-if="booking.event_type_id === 1"
        class="my-3"
      >
        <p class="text-lg font-bold my-2 uppercase">
          SPECIAL INSTRUCTIONS
        </p>
        <p class="mb-3">
          <span class="underline">Song/Artist Request</span>: TBD Buyer must provide song suggestions and/or specic requests via questionnaire sent prior to the event. Suggested song lists shall be provided no later than 30 days
          prior to the Performance. Specific Artist Request lists shall be provided no later than 60 days prior to
          Performance.
        </p>
        <p class="mb-3">
          <span class="underline">Break Music</span>: Artist provides break music
        </p>
        <p class="mb-3">
          <span class="underline">Attire</span>: Artist shall dress in SEMI-FORMAL. Please ask if there are any questions.
        </p>
        <p class="mb-3">
          <span class="underline">Stage, Performance Area, and Size of Event:</span> <br>Artist shall NOT be required to provide a stage on which to perform, unless otherwise agreed to in writing by
          Artist and Buyer. Additional fees may be incurred if Artist provides a stage.
        </p>
        <p class="mb-3">
          <span class="underline">Hospitality</span>:Vendor meals will be provided for Artist at discretion of buyer. TBD Guest(s) of Artist(s) are
          permitted.
        </p>
        <p class="mb-3">
          <span class="underline">Dances</span>: <span class="font-bold underline"> Exact versions must be provided by buyer no later than 30 days prior to the performance.
          </span> FIRST DANCE, FATHER BRIDE, MOTHER GROOM, MONEY DANCE, GARTER
        </p>
        <p class="mb-3 underline font-bold">
          -All special dances will be determined by Buyer no later than 30 days prior to performance.
        </p>
      </div>
      <div class="mt-8">
        <p class="font-bold">
          Buyer
        </p>
        <p>I Agree to the terms and conditions of this contract</p>
        <div>
          <strong class="underline">{{ signatureBuyerName }}</strong> - <strong>{{ new Date().toLocaleDateString() }}</strong>
        </div>
        <div v-if="hasBuyerNameOverride">
          By: <strong>{{ firstSignerLabel }}</strong>, on behalf of {{ displayBuyerName }}
        </div>
        <div class="mt-4">
          Signature: ___________________________
        </div>
        <p class="text-xs text-gray-400 mt-2">
          The contract has one signature block like this for each signer you choose when sending or downloading it.
        </p>
      </div>
    </div>
  </div>
</template>

  <script setup>
import { ref, onMounted, watch, computed, toRef } from 'vue';
import draggable from 'vuedraggable';
import Button from 'primevue/button';
import Toolbar from 'primevue/toolbar';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import { DateTime } from 'luxon';
import { useDeposit } from '@/composables/useDeposit';
import { DEFAULT_BALANCE_DUE_DAYS, balanceDueClause, balanceDueDays } from '@/utils/balanceDue';


  const props = defineProps({
    initialTerms: {
      type: Array,
      required: true
    },
    booking: {
      type: Object,
      required: true
    },
    band: {
      type: Object,
      required: true
    },
    buyerNameOverride: {
      type: String,
      default: ''
    },
    balanceDueDays: {
      type: Number,
      default: null
    }
  });

  const emit = defineEmits(['update:terms', 'update:buyerNameOverride', 'update:balanceDueDays', 'save', 'generate-pdf', 'send-contract']);

  const bookingRef = toRef(props, 'booking');
  const { depositAmount, remainingAmount } = useDeposit(bookingRef);
  const hasDeposit = computed(() => parseFloat(depositAmount.value) > 0);

  // Blank means the standard terms (null); otherwise whole days before the show.
  const balanceDueLocal = ref(props.balanceDueDays ?? '');
  const balanceDueValue = computed(() => {
    const raw = balanceDueLocal.value;
    if (raw === '' || raw === null || raw === undefined) return null;
    const days = Number(raw);
    return Number.isInteger(days) && days >= 0 ? days : null;
  });
  const dueDays = computed(() => balanceDueDays(balanceDueValue.value));
  const dueClause = computed(() => balanceDueClause(balanceDueValue.value));
  const emitBalanceDueUpdate = () => {
    emit('update:balanceDueDays', balanceDueValue.value);
  };

  const termsLocal = ref([]);
  const editMode = ref(false);

  // Seeded once from the parent (which sources it from booking.contract).
  // Unlike termsLocal, no watch: the parent only ever receives updates from
  // this child after mount, so there's nothing to re-sync downward.
  const buyerNameLocal = ref(props.buyerNameOverride ?? '');

  const emitBuyerNameUpdate = () => {
    emit('update:buyerNameOverride', buyerNameLocal.value);
  };

  const hasBuyerNameOverride = computed(
    () => !!(buyerNameLocal.value && buyerNameLocal.value.trim().length),
  );

  // "Devon Hyde, President/CEO" when the contact has a title on this booking.
  const signerLabel = (contact) =>
    contact ? [contact.name, contact.pivot?.title].filter(Boolean).join(', ') : '';
  const firstSignerLabel = computed(() => signerLabel(props.booking.contacts?.[0]));

  // The contracting party is name-only, as in the PDF; the title belongs to
  // the signature block.
  const displayBuyerName = computed(() =>
    hasBuyerNameOverride.value
      ? buyerNameLocal.value
      : props.booking.contacts?.[0]?.name,
  );

  const signatureBuyerName = computed(() =>
    hasBuyerNameOverride.value ? buyerNameLocal.value : firstSignerLabel.value,
  );

  const formattedDate = computed(() => {
    if (!props.booking.start_date) return null;
    const dt = DateTime.fromISO(props.booking.start_date);
    if (!dt.isValid) return null;
    return dt.toFormat('MM/dd/yyyy');
  });

  // Sorted events for the multi-event "Performances:" list. Mirrors the
  // Blade template's $booking->events->sortBy(['date', 'id']) ordering.
  const sortedEvents = computed(() => {
    const events = props.booking.events ?? [];
    return [...events].sort((a, b) => {
      const dateA = a.date ?? '';
      const dateB = b.date ?? '';
      if (dateA !== dateB) return dateA.localeCompare(dateB);
      return (a.id ?? 0) - (b.id ?? 0);
    });
  });

  // Matches the Blade's Carbon format('D n/j/Y') — e.g. "Wed 6/12/2026".
  const formatEventDate = (dateStr) => {
    if (!dateStr) return '';
    const dt = DateTime.fromISO(dateStr);
    if (!dt.isValid) return '';
    return dt.toFormat('ccc M/d/yyyy');
  };

  // Matches the Blade's Carbon format('g:i A') — e.g. "7:30 PM".
  // Accepts "HH:mm" or "HH:mm:ss" strings.
  const formatEventTime = (timeStr) => {
    if (!timeStr) return '';
    const parts = timeStr.split(':');
    if (parts.length < 2) return timeStr;
    const dt = DateTime.fromObject({
      hour: parseInt(parts[0], 10),
      minute: parseInt(parts[1], 10),
    });
    if (!dt.isValid) return timeStr;
    return dt.toFormat('h:mm a');
  };

  // Mirrors the PDF Blade's overtime formula:
  //   (price / total_duration) * 1.5 / event_count
  // Single-event bookings (event_count == 1) collapse to today's value
  // identically; multi-event bookings divide the per-hour overtime evenly
  // across each performance so the contract states one rate, once.
  const overtimeRate = computed(() => {
    const price = parseFloat(props.booking.price) || 0;
    const duration = parseFloat(props.booking.total_duration) || 0;
    const eventCount = props.booking.event_count ?? 0;
    if (duration <= 0 || eventCount <= 0) return '0.00';
    return ((price / duration) * 1.5 / eventCount).toFixed(2);
  });

  const overtimeTitle = computed(() => {
    const price = parseFloat(props.booking.price) || 0;
    const duration = parseFloat(props.booking.total_duration) || 0;
    const eventCount = props.booking.event_count ?? 0;
    return `(price/duration) x 1.5 / events = (${price} / ${duration}) * 1.5 / ${eventCount} = $${overtimeRate.value}`;
  });

  onMounted(() => {
    termsLocal.value = props.initialTerms.map((term, index) => ({
      id: index,
      title: term.title,
      content: term.content
    }));
  });

  const emitUpdate = () => {
    emit('update:terms', termsLocal.value);
  };

  const addSection = () => {
    termsLocal.value.push({
      id: Date.now(),
      title: '',
      content: ''
    });
    emitUpdate();
  };

  const removeSection = (id) => {
    termsLocal.value = termsLocal.value.filter(term => term.id !== id);
    emitUpdate();
  };

  const toggleEditMode = () => {
    editMode.value = !editMode.value;
  };

  watch(() => props.initialTerms, (newTerms) => {
    termsLocal.value = newTerms.map((term, index) => ({
      id: index,
      title: term.title,
      content: term.content
    }));
  }, { deep: true });
  </script>
