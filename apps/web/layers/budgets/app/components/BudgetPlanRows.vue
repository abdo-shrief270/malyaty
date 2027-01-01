<script setup lang="ts">
import type { Money } from '~/types/api'
import type { PlanRow } from '../utils/budget-plan'

// An amount for each category, with what was spent there last month beside the field. A row that was saved before and is taken out
// stays below the others until the plan is saved, so that it can be brought back.
//
//   lastMonth   what each category cost; null leaves the line out
//   errors      why an amount was refused, by the id of its category
//   words       the texts of the way: `label` of a field, `out` for a row that is taken out
const rows = defineModel<PlanRow[]>('rows', { required: true })
const out = defineModel<PlanRow[]>('out', { required: true })
const props = defineProps<{ currency: string; lastMonth: ReadonlyMap<string, Money> | null; errors: Record<string, string | null | undefined>; words: { label: (name: string) => string; out: string } }>()

const { t } = useI18n()
const { money } = useBudgetText()
const categories = useCategories()

const about = (row: PlanRow): string => {
  const spent = props.lastMonth?.get(row.category.id)
  return spent ? t('budgets.setup.last_month', { amount: money(spent) }) : t('budgets.setup.last_month_none')
}

const root = useTemplateRef<HTMLElement>('root')
async function toAmount(id: string): Promise<void> {
  await nextTick()
  root.value?.querySelector<HTMLElement>(`[data-plan-row="${id}"] input`)?.focus()
}

function takeOut(row: PlanRow): void {
  const giveBack = rowPlace('data-plan-row', row.category.id, '[data-testid="add-category"]')
  rows.value = rows.value.filter((item) => item !== row)
  if (row.saved !== null) out.value = [...out.value, row]
  void giveBack()
}
function bringBack(row: PlanRow): void {
  out.value = out.value.filter((item) => item !== row)
  rows.value = [...rows.value, row]
  void toAmount(row.category.id)
}

const isAdding = ref(false)
const picked = ref<string | null>(null)
async function startAdding(): Promise<void> {
  isAdding.value = true
  await nextTick()
  root.value?.querySelector<HTMLElement>('[data-adding] input')?.focus()
}
watch(picked, async (id) => {
  if (!id) return
  const category = categories.find(id)
  const removed = out.value.find((row) => row.category.id === id)
  if (removed) bringBack(removed)
  else if (category && !rows.value.some((row) => row.category.id === id)) rows.value = [...rows.value, newPlanRow(category)]
  isAdding.value = false
  picked.value = null
  await toAmount(id)
})
</script>

<template>
  <div ref="root" class="flex flex-col gap-4">
    <ul v-if="rows.length" class="divide-y divide-line border-b border-line">
      <li v-for="row in rows" :key="row.category.id" class="flex flex-wrap items-center gap-x-3.5 gap-y-2 py-3 first:pt-0" :data-plan-row="row.category.id">
        <CategoryIcon :icon="row.category.icon" :color="row.category.color" />
        <div class="min-w-0 flex-1 basis-32">
          <p class="text-row break-words text-ink"><bdi>{{ row.category.name }}</bdi></p>
          <p v-if="lastMonth" class="text-caption text-muted" data-testid="last-month">{{ about(row) }}</p>
        </div>
        <div class="flex items-start gap-1 max-sm:w-full max-sm:ps-[54px]">
          <MoneyInput v-model="row.amount" v-model:invalid="row.invalid" class="w-full sm:w-44" :currency="currency" :label="words.label(isolate(row.category.name))" hide-label :error="errors[row.category.id]" />
          <button type="button" class="inline-flex size-11 shrink-0 items-center justify-center rounded-full text-muted hover:text-ink" :aria-label="t('budgets.setup.take_out', { name: isolate(row.category.name) })" :title="t('budgets.setup.take_out', { name: isolate(row.category.name) })" data-testid="take-out" @click="takeOut(row)">
            <UiIcon name="x" :size="18" />
          </button>
        </div>
      </li>
    </ul>
    <div v-if="isAdding" class="flex items-end gap-2 max-w-md" data-adding>
      <CategoryPicker v-model="picked" kind="expense" class="min-w-0 flex-1" :label="t('budgets.setup.which')" />
      <UiButton variant="link" @click="isAdding = false; keepFocus('[data-testid=\'add-category\']')">{{ t('common.cancel') }}</UiButton>
    </div>
    <div v-else><UiButton variant="secondary" icon="plus" class="bg-ground!" data-testid="add-category" @click="startAdding">{{ t('budgets.setup.add') }}</UiButton></div>
    <div v-if="out.length" class="flex flex-col gap-1" data-testid="plan-out">
      <p class="text-caption text-muted">{{ words.out }}</p>
      <ul>
        <li v-for="row in out" :key="row.category.id" class="flex min-h-11 flex-wrap items-center justify-between gap-x-3" :data-plan-out="row.category.id">
          <bdi class="min-w-0 text-body break-words text-ink">{{ row.category.name }}</bdi>
          <UiButton variant="link" data-testid="bring-back" @click="bringBack(row)">{{ t('budgets.setup.bring_back') }}</UiButton>
        </li>
      </ul>
    </div>
  </div>
</template>
