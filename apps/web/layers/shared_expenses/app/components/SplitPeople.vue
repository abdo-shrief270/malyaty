<script setup lang="ts">
import type { ContactSummary } from '#layers/contacts/app/types/contacts'
import type { SplitPerson, SplitShares } from '../composables/useSplitShares'
import type { SplitMethod } from '../types/splits'

// Who shares a cost and how: each with what their part comes to, at once.
//
//   errorOf   what the API said about one of them, or about all (without a person)
const props = defineProps<{ shares: SplitShares; currency: string; checked: boolean; disabled?: boolean; errorOf: (person?: SplitPerson) => string | null }>()

const { t } = useI18n()
const { money } = useWorkText()
const { shares } = props
const methods: SplitMethod[] = ['equal', 'exact', 'percent']

const problem = (one: SplitPerson): string | null => (props.checked ? shares.problemOf(one) : null) ?? props.errorOf(one)
const listProblem = computed(() => {
  if (shares.isOver.value) return t(`splits.form.over.${shares.method.value === 'percent' ? 'percent' : 'exact'}`)
  return props.checked && !shares.others.value.length ? t('splits.form.missing.people') : props.errorOf()
})
/** Something is paid of it, so their part stays in one way or another. */
const paidOf = ({ due }: SplitPerson): number => (due ? due.settled.amount + due.waiting.amount : 0)

// --- one more ---------------------------------------------------------------------------------------------------------
const root = useTemplateRef<HTMLElement>('root')
const isAdding = ref(false)
const picked = shallowRef<ContactSummary | null>(null)
const twice = ref<string | null>(null)
const isFull = computed(() => shares.people.value.length >= 50)

async function focusOn(selector: string): Promise<void> {
  await nextTick()
  root.value?.querySelector<HTMLElement>(selector)?.focus()
}
async function open(): Promise<void> {
  twice.value = null
  isAdding.value = true
  await focusOn('[data-testid="contact-picker"]')
}
async function onPicked(contact: ContactSummary | null): Promise<void> {
  if (!contact) return
  // The field starts over for the next one.
  picked.value = contact
  await nextTick()
  picked.value = null
  if (shares.has(contact.id)) {
    twice.value = t('splits.form.twice', { name: isolate(contact.name) })
    return
  }
  const { key } = shares.add(contact)
  isAdding.value = false
  twice.value = null
  await focusOn(shares.method.value === 'equal' ? '[data-testid="add-person"]' : `[data-share="${key}"] input`)
}
async function takeOut(one: SplitPerson): Promise<void> {
  shares.remove(one)
  await focusOn(isAdding.value ? '[data-testid="contact-picker"]' : '[data-testid="add-person"]')
}
defineExpose({ isAdding })
</script>

<template>
  <div ref="root" class="flex flex-col">
    <div role="group" :aria-label="t('splits.form.how')" class="mb-2 flex flex-wrap gap-2">
      <CategoryFilterChip v-for="way in methods" :key="way" :label="t(`splits.methods.${way}`)" :pressed="shares.method.value === way" :disabled="disabled" :data-method="way" @click="shares.setMethod(way)" />
    </div>
    <ul class="divide-y divide-line">
      <li v-for="one in shares.people.value" :key="one.key" class="flex flex-wrap items-center gap-x-3 gap-y-2 py-2.5" :data-share="one.key" :data-contact="one.contact?.id ?? 'me'">
        <UiAvatar :name="one.contact?.name ?? t('splits.you')" />
        <div class="min-w-24 flex-1">
          <p class="text-row break-words text-ink"><bdi>{{ one.contact?.name ?? t('splits.you') }}</bdi></p>
          <p class="text-caption text-muted">{{ one.contact ? (paidOf(one) ? t('splits.form.paid', { amount: money({ amount: paidOf(one), currency }) }) : t('splits.will_owe')) : t('splits.own_part') }}</p>
        </div>
        <div class="ms-auto flex max-w-full items-center gap-3">
          <MoneyInput
            v-if="one.contact && shares.method.value === 'exact'"
            v-model="one.amount"
            v-model:invalid="one.invalid"
            :currency="currency"
            :label="t('splits.form.part_of', { name: isolate(one.contact.name) })"
            hide-label
            :name="`part-${one.key}`"
            :error="problem(one)"
            class="w-40"
          />
          <template v-else>
            <UiInput
              v-if="one.contact && shares.method.value === 'percent'"
              v-model="one.percent"
              :label="t('splits.form.percent_of', { name: isolate(one.contact.name) })"
              hide-label
              :name="`percent-${one.key}`"
              inputmode="decimal"
              dir="ltr"
              autocomplete="off"
              placeholder="%"
              :maxlength="10"
              :error="problem(one)"
              class="w-24"
            />
            <UiMoney :amount="shares.partOf(one) ?? 0" :currency="currency" class="wrap-anywhere text-amount text-ink" :class="{ 'text-muted': shares.partOf(one) === null }" />
          </template>
          <UiIconButton v-if="one.contact && !paidOf(one)" icon="x" :label="t('splits.form.take_out', { name: isolate(one.contact.name) })" :disabled="disabled" data-testid="take-out" @click="takeOut(one)" />
          <UiButton v-else-if="!one.contact && !shares.withMe.value && shares.method.value === 'equal'" variant="secondary" size="sm" data-testid="count-me" @click="shares.withMe.value = true">{{ t('splits.form.count_me') }}</UiButton>
        </div>
        <p v-if="shares.method.value === 'equal' && problem(one)" role="alert" class="w-full text-caption font-semibold text-danger">{{ problem(one) }}</p>
      </li>
    </ul>
    <p v-if="listProblem" role="alert" class="pt-2 text-caption font-semibold text-danger" data-testid="shares-error">{{ listProblem }}</p>
    <div class="flex flex-col items-start gap-3 pt-3">
      <template v-if="isAdding">
        <ContactPicker :model-value="picked" :label="t('splits.form.who')" flow="in" :error="twice" class="w-full max-w-sm" @update:model-value="onPicked" />
      </template>
      <UiButton v-else-if="!isFull" variant="secondary" icon="user-plus" :disabled="disabled" data-testid="add-person" @click="open">{{ t('splits.form.add_person') }}</UiButton>
      <p v-else class="text-caption text-muted">{{ t('splits.form.full') }}</p>
    </div>
  </div>
</template>
