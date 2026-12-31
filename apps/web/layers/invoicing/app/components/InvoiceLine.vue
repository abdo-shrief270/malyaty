<script setup lang="ts">
import type { InvoiceDraftLine } from '../utils/invoices'

// One line of an invoice that is being written. What came from a stage or from hours says so; the quantity of hours is theirs.
//
//   problems   what is wrong, by field; `line` stands under all of it
const line = defineModel<InvoiceDraftLine>('line', { required: true })
const props = defineProps<{ number: number; currency: string; problems: Partial<Record<'description' | 'quantity' | 'price' | 'line', string | null>> }>()
defineEmits<{ remove: [] }>()

const { t } = useI18n()
const { counted } = useWorkText()
const amount = computed(() => invoiceLineAmount(line.value))
const isTime = computed(() => line.value.time.length > 0)
const from = computed(() => (line.value.milestone ? t('invoices.form.from_stage') : isTime.value ? counted('invoices.form.from_time', line.value.time.length) : ''))
/** A second line can be typed; it is smaller on the invoice. */
const rows = computed(() => Math.min(3, Math.max(1, line.value.description.split('\n').length)))
</script>

<template>
  <div role="group" :aria-label="t('invoices.form.line', { number })" class="flex flex-col gap-3 rounded-tile bg-ground p-[14px]" :data-line="line.key">
    <UiField v-slot="{ id, describedBy, invalid }" :label="t('invoices.form.description')" required :error="props.problems.description">
      <textarea
        :id="id"
        v-model="line.description"
        :rows="rows"
        name="description"
        :maxlength="500"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        class="field-sizing-content min-h-11 w-full resize-none rounded-field border bg-ground px-4 py-2.5 text-body text-ink"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
      />
    </UiField>
    <div class="grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)] items-start gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,3fr)_minmax(0,3fr)]">
      <UiInput v-model="line.quantity" :label="t('invoices.form.quantity')" name="quantity" inputmode="decimal" autocomplete="off" :readonly="isTime" :maxlength="14" :error="props.problems.quantity" />
      <MoneyInput v-model="line.price" v-model:invalid="line.wrong" :currency="currency" :label="t(isTime ? 'invoices.form.hour_price' : 'invoices.form.price')" name="price" :error="props.problems.price" />
      <p class="self-end pb-2 text-end text-amount text-ink max-sm:col-span-2 max-sm:pb-0" data-testid="line-amount"><span class="sr-only">{{ t('invoices.form.amount') }}</span><UiMoney :amount="amount ?? 0" :currency="currency" class="wrap-anywhere" /></p>
    </div>
    <UiNotice v-if="props.problems.line" kind="danger" data-testid="line-problem">{{ props.problems.line }}</UiNotice>
    <div class="flex items-center justify-between gap-3">
      <span class="text-caption text-muted" data-testid="line-from">{{ from }}</span>
      <UiButton variant="link" class="px-0!" :aria-label="t('invoices.form.remove_of', { number })" data-testid="line-remove" @click="$emit('remove')">{{ t('invoices.form.remove') }}</UiButton>
    </div>
  </div>
</template>
