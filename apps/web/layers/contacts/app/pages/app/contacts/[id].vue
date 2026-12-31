<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Contact, ContactBalance } from '../../../types/contacts'

// One contact (packages/contracts/openapi/contacts.yaml): how to reach them, what is open between them and the workspace, and
// the amounts behind that. The last two only for who holds `dues.view`. What a person may do comes from `can`.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const labels = useLabels()
const toasts = useToasts()
const people = useWorkspacePeople()
const stillHere = useStillHere()

const id = String(route.params.id)
const canView = computed(() => can('contacts.view'))
const seesDues = computed(() => can('dues.view'))
const none = Promise.resolve(null)

const contact = useRecord<Contact | null>(async () => (canView.value ? (await api.get<ApiData<Contact>>(`/contacts/${id}`)).data : none))
const shown = computed(() => contact.data.value)
useHead({ title: () => shown.value?.name ?? t('contacts.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(load: () => Promise<void>): Promise<void> {
  await load()
  await giveFocusBack()
}

// --- who they are here ------------------------------------------------------------------------------------------------
watch(
  () => shown.value?.linked_user_id,
  (linked) => {
    if (linked && !people.data.value) void people.reload()
  },
)
const linkedName = computed(() => {
  const person = people.data.value?.find((item) => item.id === shown.value?.linked_user_id)
  if (!person) return t('contacts.linked.somebody')
  return person.isMe ? t('contacts.linked.me', { name: person.name }) : person.name
})

// --- what is open ---------------------------------------------------------------------------------------------------
const balance = useLoad(async () => (canView.value && seesDues.value ? (await api.get<ApiData<ContactBalance>>(`/contacts/${id}/balance`)).data : null))
const isEven = computed(() => !balance.data.value?.receivable.length && !balance.data.value?.payable.length)
/** One line in the base currency says it already. */
const showInBase = computed(() => {
  const open = balance.data.value
  if (!open) return false
  return open.receivable.length + open.payable.length > 1 || open.in_base.is_converted || open.in_base.unconverted_currencies.length > 0
})
const net = computed(() => balance.data.value?.in_base.net ?? null)
/** None of it could be converted, so there is no total. */
const hasTotal = computed(() => {
  const open = balance.data.value
  if (!open) return false
  return [...open.receivable, ...open.payable].some((money) => !open.in_base.unconverted_currencies.includes(money.currency))
})

const history = ref(false)
const dues = useDueList(() => (history.value ? { sort: '-created_at', filter: { contact_id: id } } : { sort: 'due_on', filter: { contact_id: id, status: 'open,partial' } }))
async function more(): Promise<void> {
  const before = dues.items.value.length
  await dues.loadMore()
  await nextTick()
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-due-id] a')[before]?.focus()
}
const addDue = computed(() => (seesDues.value && can('dues.create') && shown.value && !shown.value.is_archived ? localePath({ path: '/app/dues/new', query: { contact: id } }) : null))

// What was recorded with them, by the layer of transactions: a member who may not see those has no way there.
const transactionsOf = computed(() => (can('transactions.view') ? localePath({ path: '/app/transactions', query: { contact: id } }) : null))
const addTransaction = computed(() => (transactionsOf.value && can('transactions.create') && !shown.value?.is_archived ? localePath({ path: '/app/transactions/new', query: { contact: id } }) : null))

// --- change ---------------------------------------------------------------------------------------------------------
const formOpen = ref(false)

const asking = ref<'archive' | 'remove'>('archive')
const askOpen = ref(false)
const ask = useFormSubmit()
// Something was recorded with them, which keeps them from being deleted; archiving does what the person wants.
const inUse = ref(false)
const instead = computed(() => inUse.value && !!shown.value?.can.update && !shown.value.is_archived)

function question(what: 'archive' | 'remove'): void {
  asking.value = what
  inUse.value = false
  ask.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen) void giveFocusBack()
})

const dialog = computed(() => {
  const name = isolate(shown.value?.name)
  if (inUse.value) {
    return {
      title: t('contacts.in_use.title', { name }),
      message: t(instead.value ? 'contacts.in_use.text' : shown.value?.is_archived ? 'contacts.in_use.archived' : 'contacts.in_use.ask_manager'),
      confirm: t('contacts.archive.action'),
    }
  }
  if (asking.value === 'remove') return { title: t('contacts.remove.title', { name }), message: t('contacts.remove.text'), confirm: t('common.delete') }
  return { title: t('contacts.archive.title', { name }), message: t('contacts.archive.text'), confirm: t('contacts.archive.action') }
})

async function setArchived(archived: boolean): Promise<void> {
  try {
    contact.set((await api.patch<ApiData<Contact>>(`/contacts/${id}`, { is_archived: archived })).data)
  } catch (cause) {
    if (!isBehind(cause) || !stillHere()) throw cause
    await contact.refresh()
    if (shown.value?.is_archived !== archived || !isAnswerLost(cause)) throw cause
  }
}

async function remove(): Promise<void> {
  try {
    await api.delete(`/contacts/${id}`)
  } catch (cause) {
    // Somebody else deleted them: that is what was wanted.
    if (isGone(cause)) return
    if (isBehind(cause) && stillHere()) {
      await contact.refresh()
      if (isAnswerLost(cause) && isGone(contact.error.value)) return
    }
    throw cause
  }
}

async function confirm(): Promise<void> {
  const name = isolate(shown.value?.name)
  const archive = asking.value === 'archive' || instead.value
  const { ok } = await ask.run(() => (archive ? setArchived(true) : remove()))
  if (!stillHere()) return
  if (!ok) {
    if (!archive && ask.errorCode.value === 'contact_in_use') {
      inUse.value = true
      ask.clear()
    }
    return
  }
  askOpen.value = false
  toasts.success(t(archive ? 'contacts.archive.done' : 'contacts.remove.done', { name }))
  if (!archive) await navigateTo(localePath('/app/contacts'), { replace: true })
}

const restoring = useFormSubmit()
async function restore(): Promise<void> {
  const { ok } = await restoring.run(() => setArchived(false))
  if (!stillHere()) return
  if (ok) toasts.success(t('contacts.restore.done', { name: isolate(shown.value?.name) }))
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="localePath('/app/contacts')" :label="t('contacts.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('contacts.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="contact.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown" :error="contact.error.value" :gone="t('contacts.gone')" @retry="retry(contact.load)" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="contact">
      <UiPageHeader :title="shown.name" class="mb-0!">
        <template v-if="shown.can.update || shown.can.delete" #actions>
          <UiButton v-if="shown.can.update" variant="secondary" size="sm" data-testid="contact-edit" @click="formOpen = true">{{ t('common.edit') }}</UiButton>
          <UiButton v-if="shown.can.update && shown.is_archived" variant="secondary" size="sm" :loading="restoring.pending.value" data-testid="contact-restore" @click="restore">{{ t('contacts.restore.action') }}</UiButton>
          <UiButton v-else-if="shown.can.update" variant="secondary" size="sm" data-testid="contact-archive" @click="question('archive')">{{ t('contacts.archive.action') }}</UiButton>
          <UiButton v-if="shown.can.delete" variant="secondary" size="sm" data-testid="contact-delete" @click="question('remove')">{{ t('common.delete') }}</UiButton>
        </template>
      </UiPageHeader>

      <UiNotice v-if="restoring.error.value" kind="danger" data-testid="restore-error">{{ restoring.error.value }}</UiNotice>
      <UiNotice v-if="contact.stale.value" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="retry(contact.refresh)">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <UiNotice v-if="shown.is_archived" data-testid="contact-archived">{{ t('contacts.archive.is') }}</UiNotice>

      <div v-if="transactionsOf" class="flex flex-wrap gap-3">
        <UiButton v-if="addTransaction" size="sm" icon="plus" :to="addTransaction" data-testid="contact-add-transaction">{{ t('contacts.transactions.add') }}</UiButton>
        <UiButton variant="secondary" size="sm" :to="transactionsOf" data-testid="contact-transactions">{{ t('contacts.transactions.see') }}</UiButton>
      </div>

      <div class="grid items-start gap-[22px] lg:grid-cols-2">
        <UiCard :title="t('contacts.about')">
          <dl class="flex flex-col divide-y divide-line">
            <div class="py-3">
              <dt class="text-caption text-muted">{{ t('contacts.role_filter.label') }}</dt>
              <dd class="text-body text-ink" data-testid="contact-roles">{{ labels.list(rolesOf(shown).map((role) => t(`contacts.roles.${role}`))) }}</dd>
            </div>
            <div v-if="shown.phone" class="py-3">
              <dt class="text-caption text-muted">{{ t('contacts.form.phone') }}</dt>
              <dd class="text-body text-ink">
                <a v-if="phoneHref(shown.phone)" :href="phoneHref(shown.phone)!" class="inline-flex min-h-11 items-center gap-2 font-semibold text-primary hover:text-primary-strong" data-testid="contact-phone"><UiIcon name="phone" :size="20" /><span class="ltr-run wrap-anywhere">{{ shown.phone }}</span></a>
                <span v-else class="ltr-run wrap-anywhere">{{ shown.phone }}</span>
              </dd>
            </div>
            <div v-if="shown.email" class="py-3">
              <dt class="text-caption text-muted">{{ t('contacts.form.email') }}</dt>
              <dd><a :href="emailHref(shown.email)" class="inline-flex min-h-11 items-center gap-2 text-body font-semibold text-primary hover:text-primary-strong" data-testid="contact-email"><UiIcon name="mail" :size="20" /><span class="ltr-run wrap-anywhere">{{ shown.email }}</span></a></dd>
            </div>
            <div v-if="shown.linked_user_id" class="py-3">
              <dt class="text-caption text-muted">{{ t('contacts.form.linked') }}</dt>
              <dd class="text-body text-ink" data-testid="contact-linked">{{ linkedName }}</dd>
            </div>
            <div v-if="shown.notes" class="py-3">
              <dt class="text-caption text-muted">{{ t('contacts.form.notes') }}</dt>
              <dd class="text-body whitespace-pre-line wrap-anywhere text-ink" dir="auto" data-testid="contact-notes">{{ shown.notes }}</dd>
            </div>
          </dl>
        </UiCard>

        <UiCard v-if="seesDues" :title="t('contacts.balance.title')" data-testid="contact-balance">
          <UiAsync :pending="balance.pending.value" :error="balance.error.value" :empty="isEven" :empty-message="t('contacts.balance.none')" skeleton="text" @retry="retry(balance.reload)">
            <template v-if="balance.data.value">
              <dl class="flex flex-col divide-y divide-line">
                <template v-for="direction in (['receivable', 'payable'] as const)" :key="direction">
                  <div v-if="balance.data.value[direction].length" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3" :data-direction="direction">
                    <dt class="text-body text-muted">{{ t(`dues.directions.${direction}.of_them`) }}</dt>
                    <dd class="flex flex-wrap justify-end gap-x-4">
                      <UiMoney v-for="money in balance.data.value[direction]" :key="money.currency" v-bind="money" class="wrap-anywhere text-stat text-ink" />
                    </dd>
                  </div>
                </template>
              </dl>
              <div v-if="showInBase" class="flex flex-col gap-1 border-t border-line pt-3" data-testid="contact-net">
                <p v-if="net && hasTotal" class="flex flex-wrap items-baseline gap-x-2 text-body text-ink">
                  <template v-if="net.amount">
                    <span>{{ t(net.amount > 0 ? 'contacts.balance.net_receivable' : 'contacts.balance.net_payable') }}</span>
                    <span v-if="balance.data.value.in_base.is_converted">{{ t('dues.totals.about') }}</span>
                    <UiMoney :amount="Math.abs(net.amount)" :currency="net.currency" class="wrap-anywhere text-amount" />
                  </template>
                  <span v-else>{{ t('contacts.balance.even') }}</span>
                </p>
                <DueConversionNote :conversion="balance.data.value.in_base" />
              </div>
            </template>
          </UiAsync>
        </UiCard>
      </div>

      <UiCard v-if="seesDues" :title="t('dues.title')" data-testid="contact-dues">
        <template v-if="addDue" #action><UiButton size="sm" icon="plus" :to="addDue" data-testid="add-due">{{ t('dues.add') }}</UiButton></template>
        <div class="mb-2 flex flex-wrap gap-2" role="group" :aria-label="t('dues.filter.label')">
          <CategoryFilterChip :label="t('dues.filter.owed')" :pressed="!history" data-testid="dues-owed" @click="history = false" />
          <CategoryFilterChip :label="t('dues.filter.all')" :pressed="history" data-testid="dues-all" @click="history = true" />
        </div>
        <UiAsync
          :pending="dues.pending.value"
          :error="dues.error.value"
          :empty="!dues.items.value.length"
          :empty-message="t(history ? 'contacts.balance.no_history' : 'contacts.balance.none')"
          @retry="retry(dues.reload)"
        >
          <UiList data-testid="dues"><DueRow v-for="due in dues.items.value" :key="due.id" :due="due" of="contact" /></UiList>
          <UiLoadMore :has-more="dues.hasMore.value" :loading="dues.loadingMore.value" :error="dues.moreError.value" @more="more" />
        </UiAsync>
      </UiCard>
    </div>

    <ContactFormDialog v-if="shown" v-model:open="formOpen" :contact="shown" :reload="contact.refresh" @saved="contact.set" />
    <UiConfirmDialog
      v-model:open="askOpen"
      :title="dialog.title"
      :message="dialog.message"
      :confirm-label="dialog.confirm"
      :danger="asking === 'remove' && !inUse"
      :pending="ask.pending.value"
      :error="ask.error.value"
      :confirm-disabled="inUse && !instead"
      @confirm="confirm"
    />
  </div>
</template>
