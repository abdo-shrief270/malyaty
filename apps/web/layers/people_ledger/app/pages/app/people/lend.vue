<script setup lang="ts">
import type { Loan, LoanDirection } from '../../../types/people'

// Money lent or borrowed. `?direction=borrowed` starts with the other side.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const { can } = useCapabilities()
const toasts = useToasts()

useHead({ title: () => t('people.lend.title') })
const root = ref<HTMLElement | null>(null)
usePageFocus(root)

const back = computed(() => localePath('/app/people'))
const canAdd = computed(() => can('people_ledger.create') && can('dues.create'))
const start: LoanDirection = oneOf(String(route.query.direction ?? ''), ['lent', 'borrowed'] as const) ?? 'lent'

async function onSaved(loan: Loan): Promise<void> {
  toasts.success(t(`people.lend.done.${loan.direction}`, { name: isolate(loan.due.contact.name) }))
  await navigateTo(back.value, { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="t('people.title')" />
    <UiPageHeader :title="t('people.lend.title')" />
    <SettingsNoAccess v-if="!canAdd" />
    <LoanForm v-else :direction="start" @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
