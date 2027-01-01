<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { ZakatCalculation } from '../types/zakat'

// The zakat of the years before, the latest first. What is left of one can still be paid.
//
//   without   the one of now, which stands above
//   canPay    whether somebody may record a payment
const props = defineProps<{ without: string | null; canPay: boolean }>()
defineEmits<{ pay: [calculation: ZakatCalculation] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { money, yearOf } = useZakatText()
const list = withQuietReload(useCursorList<ZakatCalculation>((cursor) => api.get<ApiPage<ZakatCalculation>>('/zakat/calculations', { query: { cursor, limit: 25 } })))
defineExpose({ reload: list.reloadQuietly })
const shown = computed(() => list.items.value.filter((item) => item.id !== props.without))

async function more(): Promise<void> {
  const before = shown.value.length
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) document.querySelectorAll<HTMLElement>('[data-zakat-year]')[before]?.querySelector<HTMLElement>('a, button')?.focus()
}
</script>

<template>
  <UiCard v-if="list.pending.value || list.error.value || shown.length || list.hasMore.value" :title="t('zakat.before.title')" data-testid="zakat-before">
    <UiAsync :pending="list.pending.value" :error="list.items.value.length ? null : list.error.value" :empty="false" @retry="list.reload()">
      <UiList>
        <UiListRow v-for="item in shown" :key="item.id" class="gap-x-3.5! [&>:last-child]:ms-auto" :data-zakat-year="item.id">
          <template #start><span class="inline-flex size-10 items-center justify-center rounded-full bg-ground text-primary-strong" aria-hidden="true"><UiIcon :name="item.is_paid ? 'check' : 'heart-handshake'" :size="20" /></span></template>
          <template #title>{{ yearOf(item) }}</template>
          <template #caption>
            <span v-if="!item.due.amount">{{ t('zakat.before.nothing_due') }}</span>
            <ZakatPayments :payments="item.payments" />
            <span v-if="openZakat(item).amount" class="block" data-testid="zakat-left">{{ t('zakat.before.left', { amount: money(openZakat(item)) }) }}</span>
            <UiButton v-if="canPay && openZakat(item).amount" variant="link" data-testid="pay-rest" @click="$emit('pay', item)">{{ t('zakat.before.pay_rest') }}</UiButton>
          </template>
          <template #end><UiMoney v-bind="item.due" class="text-amount" /></template>
        </UiListRow>
      </UiList>
      <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
    </UiAsync>
  </UiCard>
</template>
