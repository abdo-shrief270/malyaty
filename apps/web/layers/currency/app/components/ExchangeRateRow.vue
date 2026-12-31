<script setup lang="ts">
import type { ExchangeRate } from '../types/currency'

// One currency on the rates page: its rate both ways round, where that comes from, and what may be done with it.
// Without a `rate` nobody knows one for the day.
const props = defineProps<{ code: string; name: string; rate: ExchangeRate | null; on: string; canManage: boolean }>()

defineEmits<{ edit: []; remove: [] }>()

const { t, locale } = useI18n()

const sides = computed(() => (props.rate ? rateSides(props.rate) : null))
const own = computed(() => props.rate?.source === 'override')
const source = computed(() => {
  if (!props.rate) return { kind: 'neutral' as const, text: t('currency.source.none') }
  if (own.value) return { kind: 'positive' as const, text: t('currency.source.own') }
  const older = props.rate.rate_on < props.on
  return { kind: older ? ('attention' as const) : null, text: t(older ? 'currency.source.older' : 'currency.source.feed', { date: formatDate(props.rate.rate_on, locale.value) }) }
})
</script>

<template>
  <!-- On a phone the rate has a line of its own, under the name and the actions. -->
  <li class="flex flex-wrap items-center gap-x-4 gap-y-1 py-3" :data-currency="code">
    <div class="min-w-0 flex-1 basis-40 max-sm:basis-0">
      <p class="text-row break-words text-ink">{{ name }} <bdi class="text-caption font-normal text-muted">{{ code }}</bdi></p>
      <p data-testid="rate-source">
        <UiStatus v-if="source.kind" :kind="source.kind">{{ source.text }}</UiStatus>
        <span v-else class="text-caption text-muted">{{ source.text }}</span>
      </p>
    </div>
    <div v-if="sides" class="max-sm:order-last max-sm:w-full sm:text-end">
      <p class="text-amount text-ink"><ExchangeRateText v-bind="sides[0]" /></p>
      <p class="text-caption text-muted"><ExchangeRateText v-bind="sides[1]" /></p>
    </div>
    <div v-if="canManage" class="flex shrink-0 justify-end gap-4 sm:w-48">
      <UiButton v-if="own" variant="link" :aria-label="t('currency.own.remove_of', { name })" :data-testid="`rate-remove-${code}`" @click="$emit('remove')">{{ t('currency.own.remove') }}</UiButton>
      <UiButton variant="link" :aria-label="t(own ? 'currency.own.change_of' : 'currency.own.set_of', { name })" :data-testid="`rate-edit-${code}`" @click="$emit('edit')">{{ t(own ? 'currency.own.change' : 'currency.own.set') }}</UiButton>
    </div>
  </li>
</template>
