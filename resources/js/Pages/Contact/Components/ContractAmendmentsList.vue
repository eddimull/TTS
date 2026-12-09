<template>
  <ul
    v-if="amendments.length > 0"
    class="space-y-3"
    data-testid="portal-amendments"
  >
    <li
      v-for="amendment in amendments"
      :key="amendment.id"
      class="flex items-start justify-between gap-3"
      data-testid="portal-amendment"
    >
      <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-2">
          <span class="text-sm font-medium text-blue-900 dark:text-blue-100">
            {{ amendment.title }}
          </span>
          <span
            :class="[
              'px-2 inline-flex text-xs leading-5 font-semibold rounded-full',
              amendment.is_signed
                ? 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200'
                : 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200'
            ]"
          >
            {{ amendment.is_signed ? 'Signed' : 'Awaiting signature' }}
          </span>
        </div>
        <ul
          v-if="amendment.summary.length > 0"
          class="mt-1 text-xs text-gray-700 dark:text-gray-300 space-y-0.5"
        >
          <li
            v-for="(line, index) in amendment.summary"
            :key="index"
          >
            {{ line }}
          </li>
        </ul>
        <p
          v-if="amendment.note"
          class="mt-1 text-xs text-gray-600 dark:text-gray-400 whitespace-pre-line"
        >
          {{ amendment.note }}
        </p>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
          {{ amendment.is_signed && amendment.signed_at ? `Signed ${amendment.signed_at}` : `Sent ${amendment.sent_at}` }}
        </p>
      </div>
      <a
        v-if="amendment.download_url"
        :href="amendment.download_url"
        class="shrink-0 inline-flex items-center px-3 py-1 border border-blue-300 dark:border-blue-700 text-xs font-medium rounded-md text-blue-700 dark:text-blue-200 bg-white dark:bg-blue-900/50 hover:bg-blue-50 dark:hover:bg-blue-900/70"
      >
        Download
      </a>
    </li>
  </ul>
</template>

<script setup>
// Amendments to a booking's signed contract, as the client portal lists them:
// only ones the client has been sent or has signed.
defineProps({
  amendments: {
    type: Array,
    default: () => [],
  },
});
</script>
