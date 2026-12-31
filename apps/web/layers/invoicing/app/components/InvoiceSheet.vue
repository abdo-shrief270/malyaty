<script setup lang="ts">
import type { SheetData } from '../types/invoicing'

// The invoice as the client gets it, in its own language and direction: what the PDF has on it, in the same order
// (packages/contracts/openapi/invoicing.yaml). It is made of what is typed, so parts can still be missing.
const props = defineProps<{ sheet: SheetData; logo?: string | null }>()

const { word: say, date, isLoaded } = useSheetText(() => props.sheet.language)
const { t } = useI18n()
const word = (key: string): string => say(`invoices.sheet.${key}`)

const linesOf = (text: string | null | undefined): string[] => (text ?? '').split('\n').map((line) => line.trim()).filter(Boolean)
const number = (amount: number | null): string => {
  if (amount === null) return ''
  const parts = moneyParts(amount, props.sheet.currency, props.sheet.language)
  return parts.sign + parts.number
}
const money = (amount: number) => moneyParts(amount, props.sheet.currency, props.sheet.language)
const currency = computed(() => currencyLabel(props.sheet.currency, props.sheet.language))
const toPay = computed(() => props.sheet.total - props.sheet.paid)
const stamp = computed(() => (props.sheet.status === 'void' ? 'cancelled' : props.sheet.status === 'draft' && !props.sheet.number ? 'draft' : null))
/** The steps from the lines to what is to be paid, where they are not the same. */
const steps = computed(() => [
  ...(props.sheet.discount ? [{ key: 'subtotal', amount: props.sheet.subtotal }, { key: 'discount', amount: -props.sheet.discount }] : []),
  ...(props.sheet.paid ? [{ key: 'total', amount: props.sheet.total }, { key: 'paid', amount: -props.sheet.paid }] : []),
])
const isPlain = (day: string | null): day is string => !!day && isDueDay(day)
</script>

<template>
  <section
    class="flex flex-col gap-6 rounded-field border border-line bg-ground p-4 text-nav font-normal text-ink sm:p-6"
    :class="{ invisible: !isLoaded }"
    :lang="sheet.language"
    :dir="sheet.language === 'ar' ? 'rtl' : 'ltr'"
    :aria-label="t('invoices.sheet.label')"
    data-testid="sheet"
  >
    <div class="flex items-start justify-between gap-4">
      <div class="flex min-w-0 items-center gap-3">
        <InvoiceLogo :name="sheet.from.name" :src="logo" />
        <div class="min-w-0">
          <p class="text-body font-bold break-words"><bdi>{{ sheet.from.name }}</bdi></p>
          <p v-if="sheet.from.tagline" class="break-words text-muted"><bdi>{{ sheet.from.tagline }}</bdi></p>
          <p v-for="(line, at) in linesOf(sheet.from.address)" :key="at" class="break-words text-muted"><bdi>{{ line }}</bdi></p>
        </div>
      </div>
      <div class="shrink-0 text-end">
        <p class="text-page-title leading-tight">{{ word('title') }}</p>
        <p v-if="sheet.number" class="text-caption font-semibold text-muted" data-testid="sheet-number"><bdi>{{ sheet.number }}</bdi></p>
        <p v-if="stamp" class="text-caption font-semibold text-attention" data-testid="sheet-stamp">{{ word(stamp) }}</p>
      </div>
    </div>

    <div class="flex flex-wrap justify-between gap-x-6 gap-y-4">
      <div class="min-w-0">
        <p class="font-semibold text-muted">{{ word('to') }}</p>
        <template v-if="sheet.to">
          <p class="text-body font-bold break-words"><bdi>{{ sheet.to.name }}</bdi></p>
          <p v-if="sheet.to.email" class="break-all text-muted"><bdi>{{ sheet.to.email }}</bdi></p>
          <p v-if="sheet.to.phone" class="text-muted"><bdi>{{ sheet.to.phone }}</bdi></p>
        </template>
      </div>
      <dl class="grid grid-cols-[auto_auto] content-start gap-x-4 gap-y-1">
        <template v-if="isPlain(sheet.issued_on)"><dt class="text-muted">{{ word('date') }}</dt><dd class="font-semibold">{{ date(sheet.issued_on) }}</dd></template>
        <template v-if="isPlain(sheet.due_on)"><dt class="text-muted">{{ word('pay_by') }}</dt><dd class="font-semibold">{{ date(sheet.due_on) }}</dd></template>
      </dl>
    </div>

    <table class="w-full border-collapse tabular-nums">
      <thead>
        <tr class="border-b-[1.5px] border-ink text-muted">
          <th scope="col" class="py-2 pe-2 text-start font-semibold">{{ word('for') }}</th>
          <th scope="col" class="px-2 py-2 text-end font-semibold">{{ word('quantity') }}</th>
          <th scope="col" class="px-2 py-2 text-end font-semibold">{{ word('price') }}</th>
          <th scope="col" class="py-2 ps-2 text-end font-semibold">{{ word('total') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="(item, at) in sheet.items" :key="at" class="border-b border-line align-top">
          <th scope="row" class="py-3 pe-2 text-start font-semibold wrap-anywhere">
            <span v-for="(line, row) in linesOf(item.description)" :key="row" class="block" :class="{ 'font-normal text-muted': row }"><bdi>{{ line }}</bdi></span>
          </th>
          <td class="px-2 py-3 text-end"><span class="ltr-run">{{ item.quantity }}</span></td>
          <td class="px-2 py-3 text-end"><span class="ltr-run">{{ number(item.unit) }}</span></td>
          <td class="py-3 ps-2 text-end font-semibold"><span class="ltr-run">{{ number(item.amount) }}</span></td>
        </tr>
      </tbody>
    </table>

    <div class="flex flex-col items-end gap-3">
      <dl v-if="steps.length" class="grid grid-cols-[auto_auto] gap-x-6 gap-y-1 px-4">
        <template v-for="step in steps" :key="step.key"><dt class="text-muted">{{ word(step.key) }}</dt><dd class="text-end font-semibold tabular-nums"><span class="ltr-run">{{ number(step.amount) }}</span></dd></template>
      </dl>
      <p class="flex flex-wrap items-baseline justify-end gap-x-5 rounded-field bg-surface px-4 py-3" data-testid="sheet-total">
        <span class="text-caption font-semibold">{{ word('to_pay') }}</span>
        <span class="inline-flex items-baseline gap-1.5 text-stat-lg font-extrabold tabular-nums wrap-anywhere">
          <span v-if="money(toPay).currencyFirst" class="text-[0.72em] font-normal text-muted">{{ currency }}</span>
          <span class="ltr-run">{{ number(toPay) }}</span>
          <bdi v-if="!money(toPay).currencyFirst" class="text-[0.72em] font-normal text-muted">{{ currency }}</bdi>
        </span>
      </p>
    </div>

    <div v-if="linesOf(sheet.from.payment_details).length || linesOf(sheet.notes).length" class="grid gap-x-8 gap-y-4 border-t border-line pt-4 sm:grid-cols-2">
      <div v-for="part in [{ key: 'how_to_pay', text: sheet.from.payment_details }, { key: 'notes', text: sheet.notes }].filter(({ text }) => linesOf(text).length)" :key="part.key" class="min-w-0">
        <p class="font-semibold text-muted">{{ word(part.key) }}</p>
        <p v-for="(line, at) in linesOf(part.text)" :key="at" class="wrap-anywhere"><bdi>{{ line }}</bdi></p>
      </div>
    </div>
  </section>
</template>
