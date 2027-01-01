<script setup lang="ts">
import type { Transaction } from '#layers/transactions/app/types/transactions'
import type { CardPurchase } from '../utils/schedule-plan'

// A purchase that is on a card already, chosen from the latest ones, to be paid in instalments instead.
const model = defineModel<CardPurchase | null>({ default: null })
const props = defineProps<{ account: string | null; error?: string | null }>()

const { t, locale } = useI18n()
const list = useCardPurchases(() => props.account)
const id = useId()

const nameOf = (one: Transaction): string => one.description || categoriesOf(one).map((category) => category?.name).find(Boolean) || t('transactions.types.expense')
function choose(one: Transaction): void {
  model.value = { id: one.id, title: nameOf(one), day: one.occurred_on, amount: one.amount }
}
</script>

<template>
  <fieldset data-testid="purchases" :aria-describedby="error ? `${id}-error` : undefined">
    <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('scheduled.plan.purchase.which') }}</legend>
    <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length && !list.hasMore.value" :empty-message="t('scheduled.plan.purchase.none')" :skeleton-count="2" @retry="list.reload()">
      <div class="max-h-80 overflow-y-auto rounded-field border border-muted/70 px-3">
        <label v-for="one in list.items.value" :key="one.id" class="flex min-h-14 cursor-pointer items-center gap-3 border-b border-line py-2 last:border-0 has-[:focus-visible]:outline-2 has-[:focus-visible]:-outline-offset-2 has-[:focus-visible]:outline-primary" :data-purchase-id="one.id">
          <input type="radio" name="purchase" :value="one.id" :checked="model?.id === one.id" :aria-invalid="error ? true : undefined" class="size-5 shrink-0 accent-primary outline-none" @change="choose(one)">
          <span class="min-w-0 flex-1">
            <bdi class="block text-body break-words text-ink">{{ nameOf(one) }}</bdi>
            <span class="text-caption text-muted">{{ formatDate(one.occurred_on, locale) }}</span>
          </span>
          <UiMoney v-bind="one.amount" class="text-body font-semibold text-ink" />
        </label>
        <div v-if="list.hasMore.value || list.moreError.value" class="pb-3"><UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" /></div>
      </div>
    </UiAsync>
    <p v-if="error" :id="`${id}-error`" role="alert" class="mt-1.5 text-caption font-semibold text-danger">{{ error }}</p>
    <p class="mt-1.5 text-caption text-muted">{{ t('scheduled.plan.purchase.what_happens') }}</p>
  </fieldset>
</template>
