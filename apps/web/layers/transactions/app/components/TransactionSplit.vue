<script setup lang="ts">
import type { CategoryKind } from '#layers/categories/app/types/categories'
import type { DraftLine } from '../utils/entry-draft'

// What an amount was for: one category, or parts with a category and an amount each. What is left to split stays in
// sight, and saving waits until it is nothing. `open` (a template): a part can do without an amount.
const lines = defineModel<DraftLine[]>({ required: true })
const props = withDefaults(defineProps<{ kind: CategoryKind; total: number | null; currency: string; left: bigint | null; error?: string; errorOf?: (at: number, field: 'category_id' | 'amount' | 'note') => string | undefined; open?: boolean }>(), {
  error: undefined,
  errorOf: () => undefined,
  open: false,
})

const { t, locale } = useI18n()
const { can } = useCapabilities()
const id = useId()

const isSplit = computed(() => lines.value.length > 1)
const canChoose = computed(() => can('categories.view'))
/** The note of a part stays in sight when that part is all that is left. */
const noted = reactive(new Set<string>())
watch(lines, (now) => now.forEach((line) => line.note && noted.add(line.key)), { immediate: true, deep: true })

const left = computed(() => {
  if (props.left === null || props.left === 0n) return null
  const amount = props.left < 0n ? -props.left : props.left
  // More than a number holds exactly is no amount anybody typed on purpose; the digits still have to be right.
  const digits = formatDecimal(pointAt(amount, currencyExponent(props.currency)), 'all')
  return { isOver: props.left < 0n, text: amount <= BigInt(Number.MAX_SAFE_INTEGER) ? formatMoney(Number(amount), props.currency, locale.value) : `${digits} ${props.currency}` }
})
/** The part "the rest" can go into: the last one that has none yet. */
const emptyPart = computed(() => lines.value.findLast((line) => line.amount === null && !line.invalid) ?? null)
const fillable = computed(() => (emptyPart.value && props.left !== null && props.left > 0n && props.left <= BigInt(MAX_ENTRY_AMOUNT) ? emptyPart.value : null))

const root = useTemplateRef<HTMLElement>('root')
async function focusIn(key: string, selector: string): Promise<void> {
  await nextTick()
  root.value?.querySelector<HTMLElement>(`[data-line="${key}"] ${selector}`)?.focus()
}

/** For the project and the car of the others, when they have one. */
function another(): DraftLine {
  const { project, costCenter, department } = lines.value[0] ?? {}
  return newLine({ ...(project ? { project } : {}), ...(costCenter ? { costCenter } : {}), ...(department ? { department } : {}) })
}

function split(): void {
  lines.value.push(another())
  void focusIn(lines.value[0]!.key, '[data-testid="money-input"]')
}

function add(): void {
  const line = another()
  lines.value.push(line)
  void focusIn(line.key, 'input')
}

async function remove(at: number): Promise<void> {
  lines.value.splice(at, 1)
  if (lines.value.length === 1) Object.assign(lines.value[0]!, { amount: null, invalid: false })
  await focusIn(lines.value[Math.min(at, lines.value.length - 1)]!.key, 'input')
}

function fillRest(): void {
  const line = fillable.value
  if (!line) return
  line.amount = Number(props.left)
  void focusIn(line.key, '[data-testid="money-input"]')
}
</script>

<template>
  <div ref="root" data-testid="split">
    <div v-if="!isSplit" :data-line="lines[0]!.key" class="flex flex-col gap-5">
      <div v-if="canChoose || lines[0]!.category">
        <CategoryPicker v-model="lines[0]!.category" :kind="kind" :label="t('transactions.form.category')" :error="errorOf(0, 'category_id') ?? error" />
        <UiButton variant="link" icon="split" class="mt-1" data-testid="split-start" @click="split">{{ t('transactions.split.action') }}</UiButton>
      </div>
      <UiInput v-if="noted.has(lines[0]!.key)" v-model="lines[0]!.note" :label="t('transactions.split.note')" :maxlength="500" autocomplete="off" :error="errorOf(0, 'note')" />
    </div>

    <div v-else role="group" :aria-labelledby="`${id}-title`" :aria-describedby="`${id}-left`" class="flex flex-col gap-3">
      <p :id="`${id}-title`" class="text-body font-semibold text-ink">{{ t('transactions.split.title') }}</p>
      <ol class="flex flex-col gap-3">
        <li v-for="(line, at) in lines" :key="line.key" :data-line="line.key" class="rounded-tile bg-surface p-4" data-testid="split-line">
          <div class="flex items-center justify-between gap-2">
            <p class="text-caption font-semibold text-muted">{{ t('transactions.split.part', { number: at + 1 }) }}</p>
            <UiButton variant="link" class="text-caption" :aria-label="t('transactions.split.remove_part', { number: at + 1 })" data-testid="split-remove" @click="remove(at)">{{ t('transactions.split.remove') }}</UiButton>
          </div>
          <div class="grid items-start gap-3 sm:grid-cols-2">
            <CategoryPicker v-if="canChoose || line.category" v-model="line.category" :kind="kind" :label="t('transactions.form.category')" :error="errorOf(at, 'category_id')" />
            <MoneyInput v-model="line.amount" v-model:invalid="line.invalid" :currency="currency" :label="t('transactions.form.amount')" :required="!open" :error="errorOf(at, 'amount')" />
            <UiInput v-model="line.note" class="sm:col-span-2" :label="t('transactions.split.note')" :maxlength="500" autocomplete="off" :error="errorOf(at, 'note')" />
          </div>
        </li>
      </ol>

      <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
        <p :id="`${id}-left`" role="status" class="text-body" data-testid="split-left">
          <template v-if="props.left === null">{{ t('transactions.split.no_total') }}</template>
          <UiStatus v-else-if="!left" kind="positive">{{ t('transactions.split.done') }}</UiStatus>
          <template v-else>
            <span class="text-muted">{{ t(left.isOver ? 'transactions.split.over' : 'transactions.split.left') }}</span>
            <bdi class="ms-1.5 font-bold wrap-anywhere" :class="left.isOver ? 'text-danger' : 'text-ink'">{{ left.text }}</bdi>
          </template>
        </p>
        <UiButton v-if="fillable" variant="link" data-testid="split-rest" @click="fillRest">{{ t('transactions.split.rest', { number: lines.indexOf(fillable) + 1 }) }}</UiButton>
      </div>
      <p v-if="error" role="alert" class="text-caption font-semibold text-danger" data-testid="split-error">{{ error }}</p>
      <UiButton v-if="lines.length < MAX_ENTRY_LINES" variant="secondary" size="sm" icon="plus" class="self-start" data-testid="split-add" @click="add">{{ t('transactions.split.add') }}</UiButton>
    </div>
  </div>
</template>
