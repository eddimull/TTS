<template>
  <FinanceLayout>
    <div class="py-6 px-4 flex flex-col gap-8">
      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-50">
            Tax Reports
          </h1>
          <p class="text-sm text-gray-600 dark:text-gray-300">
            Download a year's payroll, deposits and payments as CSV for your accountant or spreadsheet.
          </p>
        </div>
        <div class="flex items-end gap-3">
          <label
            v-if="bands.length > 1"
            class="flex flex-col text-sm text-gray-700 dark:text-gray-200"
          >
            Band
            <select
              :value="bandId"
              class="mt-1 rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-800"
              @change="go({ band: Number($event.target.value) })"
            >
              <option
                v-for="b in bands"
                :key="b.id"
                :value="b.id"
              >
                {{ b.name }}
              </option>
            </select>
          </label>
          <label class="flex flex-col text-sm text-gray-700 dark:text-gray-200">
            Tax year
            <select
              :value="year"
              class="mt-1 rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-800"
              @change="go({ year: Number($event.target.value) })"
            >
              <option
                v-for="y in years"
                :key="y"
                :value="y"
              >
                {{ y }}
              </option>
            </select>
          </label>
        </div>
      </div>

      <p
        v-if="!reports"
        class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-6 text-center text-gray-600 dark:text-gray-300"
      >
        Only band owners can run tax reports.
      </p>

      <template v-else>
        <!-- Payroll -->
        <section class="flex flex-col gap-3">
          <ReportHeader
            title="Payroll"
            :description="`What each person earned from performances in ${year}, split by the booking's payout configuration. Cancelled and upcoming shows are left out. Click a person to see their gigs.`"
          >
            <DownloadLink
              export-key="payroll_summary"
              label="Per-payee CSV"
              :href="downloadUrl('payroll_summary')"
            />
            <DownloadLink
              export-key="payroll"
              label="Per-gig CSV"
              :href="downloadUrl('payroll')"
            />
          </ReportHeader>
          <Tiles
            :tiles="[
              { label: 'Paid to people', value: money(payroll.summary.total_paid_out) },
              { label: 'Band cut', value: money(payroll.summary.band_cut) },
              { label: 'Gross from gigs', value: money(payroll.summary.gross) },
              { label: 'Gigs', value: payroll.summary.bookings },
            ]"
          />
          <p
            v-if="payroll.summary.bookings_without_payout_config > 0"
            class="text-sm text-amber-700 dark:text-amber-400"
          >
            {{ payroll.summary.bookings_without_payout_config }} gig(s) have no payout configuration and aren't in payroll.
          </p>
          <p
            v-if="payroll.summary.payees.length === 0"
            class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-6 text-center text-gray-600 dark:text-gray-300"
          >
            No payroll for this year.
          </p>
          <div
            v-else
            class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 overflow-x-auto"
          >
            <table class="w-full min-w-[560px] text-sm text-left text-gray-900 dark:text-gray-100">
              <thead>
                <tr class="border-b border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300">
                  <th class="px-4 py-3 font-semibold">Payee</th>
                  <th class="px-4 py-3 font-semibold">Type</th>
                  <th class="px-4 py-3 font-semibold">Gigs</th>
                  <th class="px-4 py-3 font-semibold">1099-NEC (≥ {{ money(payroll.summary.nec_threshold) }})</th>
                  <th class="px-4 py-3 font-semibold text-right">Total</th>
                </tr>
              </thead>
              <tbody
                v-for="p in payroll.summary.payees"
                :key="p.payee_key"
                :data-testid="`payee-${p.payee_key}`"
              >
                <tr
                  class="border-b border-gray-100 dark:border-gray-700 cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/50"
                  :aria-expanded="openPayee === p.payee_key"
                  tabindex="0"
                  @click="togglePayee(p.payee_key)"
                  @keydown.enter.prevent="togglePayee(p.payee_key)"
                  @keydown.space.prevent="togglePayee(p.payee_key)"
                >
                  <td class="px-4 py-2 font-medium">
                    <i
                      class="pi text-xs mr-1 text-gray-500"
                      :class="openPayee === p.payee_key ? 'pi-chevron-down' : 'pi-chevron-right'"
                    />
                    {{ p.payee }}
                  </td>
                  <td class="px-4 py-2">
                    {{ p.type ?? '' }}
                  </td>
                  <td class="px-4 py-2">
                    {{ p.gigs }}
                  </td>
                  <td class="px-4 py-2">
                    {{ p.meets_1099_threshold ? 'Review' : '' }}
                  </td>
                  <td class="px-4 py-2 text-right tabular-nums">
                    {{ money(p.total) }}
                  </td>
                </tr>
                <tr v-if="openPayee === p.payee_key">
                  <td
                    colspan="5"
                    class="bg-gray-50 dark:bg-gray-900 px-4 py-3"
                  >
                    <div class="flex items-center justify-between gap-3 mb-2">
                      <span class="font-semibold">{{ p.payee }}: {{ year }} gigs</span>
                      <DownloadLink
                        :export-key="`payroll-${p.payee_key}`"
                        label="This person's CSV"
                        :href="downloadUrl('payroll', p.payee_key)"
                      />
                    </div>
                    <table class="w-full text-sm">
                      <thead>
                        <tr class="text-gray-600 dark:text-gray-300">
                          <th class="py-1 pr-4 font-semibold">Date</th>
                          <th class="py-1 pr-4 font-semibold">Booking</th>
                          <th class="py-1 pr-4 font-semibold">Role / group</th>
                          <th class="py-1 font-semibold text-right">Amount</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr
                          v-for="(r, i) in rowsFor(p.payee_key)"
                          :key="i"
                        >
                          <td class="py-1 pr-4">
                            {{ r.date }}
                          </td>
                          <td class="py-1 pr-4">
                            {{ r.booking }}
                          </td>
                          <td class="py-1 pr-4">
                            {{ r.role ?? '' }}
                          </td>
                          <td class="py-1 text-right tabular-nums">
                            {{ money(r.amount) }}
                          </td>
                        </tr>
                      </tbody>
                    </table>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- Deposits -->
        <section class="flex flex-col gap-3">
          <ReportHeader
            title="Deposits (unearned revenue)"
            :description="`Deposits held on Dec 31, ${year} for performances in later years, whenever they were received.`"
          >
            <DownloadLink
              export-key="deposits"
              label="Download CSV"
              :href="downloadUrl('deposits')"
            />
          </ReportHeader>
          <Tiles
            :tiles="[
              { label: `Unearned at Dec 31, ${year}`, value: money(deposits.summary.total) },
              { label: `Received in ${year}`, value: money(deposits.summary.received_this_year) },
              { label: `Received before ${year}`, value: money(deposits.summary.received_earlier) },
              { label: `Unearned at Dec 31, ${year - 1}`, value: money(deposits.summary.prior_year_end_total) },
            ]"
          />
          <p
            v-if="deposits.summary.for_cancelled_bookings > 0"
            class="text-sm text-amber-700 dark:text-amber-400"
          >
            {{ money(deposits.summary.for_cancelled_bookings) }} of these deposits are on bookings that were later cancelled.
          </p>
          <ReportTable
            :columns="['Received', 'Payer', 'Booking', 'Performance', 'Amount']"
            :rows="deposits.rows.map(r => [r.date, r.payer ?? '', r.booking ?? '', r.performance_date ?? '', money(r.amount)])"
            empty="No deposits held for future performances at year end."
          />
        </section>

        <!-- Payments received -->
        <section class="flex flex-col gap-3">
          <ReportHeader
            title="All payments received"
            :description="`Every payment recorded with a date in ${year} (gross receipts).`"
          >
            <DownloadLink
              export-key="payments"
              label="Download CSV"
              :href="downloadUrl('payments')"
            />
          </ReportHeader>
          <Tiles
            :tiles="[
              { label: 'Total received', value: money(payments.summary.total) },
              { label: 'Before performance', value: money(payments.summary.before_performance) },
              { label: 'On/after performance', value: money(payments.summary.on_or_after_performance) },
              { label: 'Payments', value: payments.summary.count },
            ]"
          />
          <ReportTable
            :columns="['Method', 'Payments', 'Amount']"
            :rows="payments.summary.by_method.map(m => [m.method, m.count, money(m.amount)])"
            empty="No payments received this year."
          />
        </section>

        <p class="text-xs text-gray-500 dark:text-gray-400">
          Payroll is calculated from each booking's payout split; the app doesn't record when members were actually paid.
          The 1099-NEC column only flags totals at or over the IRS threshold for that year — check with your accountant
          about who needs a form (band owners/partners usually don't).
        </p>
      </template>
    </div>
  </FinanceLayout>
</template>

<script setup>
import { computed, h, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import FinanceLayout from './Layout/FinanceLayout.vue'

const props = defineProps({
  bands: { type: Array, required: true },
  bandId: { type: Number, default: null },
  year: { type: Number, required: true },
  reports: { type: Object, default: null },
})

const payroll = computed(() => props.reports?.payroll)
const deposits = computed(() => props.reports?.deposits)
const payments = computed(() => props.reports?.payments)

const openPayee = ref(null)
const togglePayee = (key) => { openPayee.value = openPayee.value === key ? null : key }
const rowsFor = (key) => payroll.value.rows.filter((r) => r.payee_key === key)

const years = computed(() => {
  const current = new Date().getFullYear()
  const list = []
  for (let y = current + 1; y >= current - 9; y--) list.push(y)
  if (!list.includes(props.year)) list.push(props.year)
  return list
})

const currency = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' })
const money = (n) => currency.format(Number(n ?? 0))

function go(changes) {
  router.get(route('Tax Reports'), { band: props.bandId, year: props.year, ...changes }, { preserveScroll: true })
}

function downloadUrl(exportKey, payee = undefined) {
  return route('Tax Reports', { band: props.bandId, year: props.year, download: exportKey, payee })
}

const ReportHeader = (p, { slots }) => h('div', { class: 'flex flex-wrap items-start justify-between gap-3' }, [
  h('div', [
    h('h2', { class: 'text-lg font-semibold text-gray-900 dark:text-gray-50' }, p.title),
    h('p', { class: 'text-sm text-gray-600 dark:text-gray-300 max-w-2xl' }, p.description),
  ]),
  h('div', { class: 'flex gap-2' }, slots.default?.()),
])
ReportHeader.props = ['title', 'description']

// A plain link: the browser handles the CSV attachment, no Inertia visit.
const DownloadLink = (p) => h('a', {
  href: p.href,
  download: '',
  'data-testid': `download-${p.exportKey}`,
  class: 'inline-flex items-center gap-1 rounded-md bg-blue-600 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-700',
}, [h('i', { class: 'pi pi-download' }), p.label])
DownloadLink.props = ['href', 'label', 'exportKey']

const Tiles = (p) => h('div', { class: 'grid grid-cols-2 lg:grid-cols-4 gap-3' }, p.tiles.map((t) =>
  h('div', { class: 'rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-4' }, [
    h('div', { class: 'text-sm font-semibold text-gray-600 dark:text-gray-300' }, t.label),
    h('div', { class: 'text-2xl font-bold text-gray-900 dark:text-gray-50' }, String(t.value)),
  ])))
Tiles.props = ['tiles']

const ReportTable = (p) => p.rows.length === 0
  ? h('p', { class: 'rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-6 text-center text-gray-600 dark:text-gray-300' }, p.empty)
  : h('div', { class: 'rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 overflow-x-auto' }, [
    h('table', { class: 'w-full min-w-[560px] text-sm text-left text-gray-900 dark:text-gray-100' }, [
      h('thead', [h('tr', { class: 'border-b border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300' },
        p.columns.map((c, i) => h('th', { class: ['px-4 py-3 font-semibold', i === p.columns.length - 1 ? 'text-right' : ''] }, c)))]),
      h('tbody', p.rows.map((row) => h('tr', { class: 'border-b last:border-0 border-gray-100 dark:border-gray-700' },
        row.map((cell, i) => h('td', { class: ['px-4 py-2', i === row.length - 1 ? 'text-right tabular-nums' : ''] }, String(cell)))))),
    ]),
  ])
ReportTable.props = ['columns', 'rows', 'empty']
</script>
