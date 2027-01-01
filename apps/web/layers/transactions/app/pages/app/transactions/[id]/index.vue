<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Attachment } from '#layers/attachments/app/types/attachments'
import type { Transaction } from '../../../../types/transactions'

// One transaction (packages/contracts/openapi/transactions.yaml): all there is to know about it, its files, and what a person may
// do with it, which `can` says.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const accounts = useAccounts()
const toasts = useToasts()
const recorded = useRecorded()
const stillHere = useStillHere()
const list = useTransactionsLink()

const id = String(route.params.id)
const path = `/transactions/${encodeURIComponent(id)}`
const canView = computed(() => can('transactions.view'))
const load = async () => (await api.get<ApiData<Transaction>>(path)).data
const record = useRecord<Transaction | null>(async () => (canView.value ? load() : null))
const shown = computed(() => record.data.value)
const title = computed(() => (shown.value ? shown.value.description || t(`transactions.types.${shown.value.type}`) : t('transactions.title')))
useHead({ title })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(again: () => Promise<void>): Promise<void> {
  await again()
  await giveFocusBack()
}

const sides = computed(() => (shown.value?.type === 'transfer' ? transferSides(shown.value) : null))
const cost = computed(() => (sides.value?.from.amount && sides.value.to.amount ? unitCost(sides.value.from.amount, sides.value.to.amount) : null))
const isForeign = computed(() => !!shown.value?.base_amount && shown.value.base_amount.currency !== shown.value.amount.currency)
/** What one unit was worth: as somebody typed it, or as it was looked up. */
const rate = computed(() => {
  const transaction = shown.value
  if (!transaction?.base_amount || !isForeign.value) return null
  const typed = transaction.fx_typed
  const [own, base] = [transaction.amount.currency, transaction.base_amount.currency]
  if (typed) return { unit: typed.per, currency: typed.per === own ? base : own, number: formatDecimal(typed.rate, 'all') }
  return transaction.fx_rate && !cost.value ? rateSides({ base: own, quote: base, rate: transaction.fx_rate, derived: false, source: 'feed' })[0] : null
})

/** What it and its parts are for, by name: they carry ids only. */
const names = useNamesOf()
function namesIn(of: (transaction: Transaction) => (string | null)[], find: (id: string) => Promise<{ id: string; name: string } | null>) {
  const found = shallowRef<{ id: string; name: string }[]>([])
  let wanted = ''
  watch(
    () => [...new Set(shown.value ? of(shown.value).filter((id) => id !== null) : [])].join(),
    async (now) => {
      wanted = now
      found.value = []
      const all = await Promise.all((now ? now.split(',') : []).map(async (id) => (await find(id)) ?? { id: '', name: t('transactions.form.no_name') }))
      if (stillHere() && wanted === now) found.value = all
    },
    { immediate: true },
  )
  return found
}
const ofLines = (key: 'project_id' | 'cost_center_id' | 'department_id') => (transaction: Transaction) => transaction.lines.map((line) => line[key])
const projects = namesIn(ofLines('project_id'), names.project)
const costCenters = namesIn(ofLines('cost_center_id'), names.costCenter)
const branches = namesIn((transaction) => [transaction.branch_id], names.branch)
const departments = namesIn(ofLines('department_id'), names.department)
const units = computed(() => [{ key: 'branch', to: '/app/branches', permission: 'branches.view', found: branches.value }, { key: 'department', to: '/app/departments', permission: 'departments.view', found: departments.value }].filter(({ found }) => found.length))

const attachments = computed<Attachment[]>({
  get: () => shown.value?.attachments ?? [],
  set: (files) => shown.value && record.set({ ...shown.value, attachments: files }),
})
const loadFiles = async (): Promise<Attachment[]> => (await load()).attachments

// --- what can be done -------------------------------------------------------------------------------------------------
type Step = 'post' | 'submit' | 'void'
const reached: Record<Step, (transaction: Transaction) => boolean> = {
  // One that waits for an approval stays as it is, so nothing says whether it was asked for.
  post: ({ status }) => status === 'posted',
  submit: ({ status }) => status === 'pending',
  void: ({ status }) => status === 'void',
}
const sender = useOncePost({ statusSaysIt: true })
const doing = useFormSubmit()
const running = ref<Step | null>(null)

async function step(name: Step, body?: { reason: string }): Promise<Transaction> {
  try {
    const { data } = await sender.post<ApiData<Transaction>>(`${path}/${name}`, body)
    record.set(data)
    return data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await record.refresh()
      if (isAnswerLost(cause) && shown.value && !record.stale.value && reached[name](shown.value)) return shown.value
    }
    throw cause
  } finally {
    recorded.balancesChanged()
  }
}

async function run(name: 'post' | 'submit'): Promise<void> {
  running.value = name
  const { ok, value } = await doing.run(() => step(name))
  running.value = null
  if (!stillHere()) return
  if (ok) recorded.tell(value, name === 'post' ? 'posted' : 'pending')
  await giveFocusBack()
}

const asking = ref<'void' | 'remove'>('void')
const askOpen = ref(false)
const ask = useFormSubmit()
const reason = ref('')
const reasonMissing = ref(false)

function question(what: 'void' | 'remove'): void {
  asking.value = what
  reason.value = ''
  reasonMissing.value = false
  ask.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen) void giveFocusBack()
})

async function remove(): Promise<void> {
  try {
    await api.delete(path)
  } catch (cause) {
    // Somebody else deleted it: that is what was wanted.
    if (isGone(cause)) return
    if (isBehind(cause) && stillHere()) {
      await record.refresh()
      if (isAnswerLost(cause) && isGone(record.error.value)) return
    }
    throw cause
  }
}

async function confirm(): Promise<void> {
  const cancelling = asking.value === 'void'
  if (cancelling && !reason.value.trim()) {
    reasonMissing.value = true
    return
  }
  const { ok } = await ask.run(async () => void (await (cancelling ? step('void', { reason: reason.value.trim() }) : remove())))
  if (!ok || !stillHere()) return
  askOpen.value = false
  toasts.success(t(cancelling ? 'transactions.void.done' : 'transactions.remove.done'))
  if (!cancelling) await navigateTo(list.value, { replace: true })
}

const nameOf = (account: { name: string } | null): string => account?.name ?? t('transactions.hidden_account')
const canOpen = (account: { id: string } | null): boolean => !!account && !!accounts.find(account.id)
onMounted(() => void accounts.load())
/** A cost that others can pay their part of: the API takes one that counts, in one category, that nothing else needs. */
const canSplit = computed(() => {
  const transaction = shown.value
  return !!transaction && can('shared_expenses.create') && can('dues.create') && transaction.can.update && transaction.type === 'expense' && transaction.status === 'posted' && transaction.lines.length === 1 && !transaction.in_use_by
})
const hasActions = computed(() => shown.value && (Object.values(shown.value.can).some(Boolean) || can('transactions.create')))
const rowClasses = 'flex flex-wrap items-baseline justify-between gap-x-4 py-3'
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="list" :label="t('transactions.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('transactions.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="record.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown" :error="record.error.value" :gone="t('transactions.gone')" @retry="retry(record.load)" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="transaction">
      <UiPageHeader :title="title" class="mb-0!">
        <template v-if="hasActions" #actions>
          <UiButton v-if="shown.can.post" size="sm" :loading="running === 'post'" :disabled="doing.pending.value" data-testid="do-post" @click="run('post')">{{ t('transactions.actions.post') }}</UiButton>
          <UiButton v-if="shown.can.submit" variant="secondary" size="sm" :loading="running === 'submit'" :disabled="doing.pending.value" data-testid="do-submit" @click="run('submit')">{{ t('transactions.actions.submit') }}</UiButton>
          <UiButton v-if="shown.can.update" variant="secondary" size="sm" :to="localePath(`/app/transactions/${id}/edit`)" data-testid="do-edit">{{ t('common.edit') }}</UiButton>
          <UiButton v-if="canSplit" variant="secondary" size="sm" icon="split" :to="localePath({ path: '/app/shared-expenses/new', query: { transaction: id } })" data-testid="do-split">{{ t('transactions.actions.split') }}</UiButton>
          <UiButton v-if="can('transactions.create')" variant="secondary" size="sm" :to="localePath({ path: '/app/transactions/templates/new', query: { from: id } })" data-testid="do-template">{{ t('transactions.templates.make') }}</UiButton>
          <UiButton v-if="shown.can.void" variant="secondary" size="sm" data-testid="do-void" @click="question('void')">{{ t('transactions.actions.void') }}</UiButton>
          <UiButton v-if="shown.can.delete" variant="secondary" size="sm" data-testid="do-delete" @click="question('remove')">{{ t('transactions.actions.delete') }}</UiButton>
        </template>
      </UiPageHeader>

      <UiNotice v-if="doing.error.value" kind="danger" data-testid="action-error">{{ doing.fieldError('occurred_on') ?? doing.fieldError('account_id') ?? doing.error.value }}</UiNotice>
      <UiNotice v-if="record.stale.value" kind="attention" data-testid="stale">
        {{ t('transactions.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="retry(record.refresh)">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <!-- Of a cancelled one the API still says to cancel it. -->
      <TransactionHolder v-if="shown.status !== 'void'" :transaction="shown" />

      <div class="grid items-start gap-[22px] lg:grid-cols-2">
        <UiCard as="div">
          <p class="flex items-center gap-2 text-body text-muted"><UiIcon :name="transactionIcons[shown.type]" :size="20" />{{ t(`transactions.types.${shown.type}`) }}</p>
          <p :class="shown.status === 'posted' ? 'text-ink' : 'text-muted'" data-testid="amount">
            <UiMoney v-bind="shown.amount" :plus="shown.direction === 'in' && shown.status !== 'void'" class="wrap-anywhere text-page-title" :class="{ 'text-muted!': shown.status !== 'posted', 'line-through': shown.status === 'void' }" />
          </p>
          <TransactionStatusText :transaction="shown" />
          <p v-if="shown.visibility === 'private'" class="mt-1 flex items-center gap-2 text-body font-semibold text-ink" data-testid="only-you"><UiIcon name="lock" :size="18" />{{ t('transactions.only_you') }}</p>

          <dl class="mt-3 flex flex-col divide-y divide-line border-t border-line">
            <template v-if="sides">
              <div v-for="way in (['from', 'to'] as const)" :key="way" :class="rowClasses" :data-testid="`side-${way}`">
                <dt class="text-body text-muted">{{ t(`transactions.form.${way}`) }}</dt>
                <dd class="flex flex-wrap items-baseline justify-end gap-x-3 text-body text-ink">
                  <NuxtLink v-if="canOpen(sides[way].account)" :to="localePath(`/app/accounts/${sides[way].account!.id}`)" class="inline-flex min-h-11 items-center font-semibold text-primary hover:text-primary-strong"><bdi>{{ nameOf(sides[way].account) }}</bdi></NuxtLink>
                  <bdi v-else>{{ nameOf(sides[way].account) }}</bdi>
                  <UiMoney v-if="cost && sides[way].amount" v-bind="sides[way].amount!" class="wrap-anywhere text-row" />
                </dd>
              </div>
              <div v-if="cost" :class="rowClasses">
                <dt class="text-body text-muted">{{ t('transactions.facts.cost') }}</dt>
                <dd class="text-body text-ink"><ExchangeRateText v-bind="cost" /></dd>
              </div>
            </template>
            <div v-else :class="rowClasses">
              <dt class="text-body text-muted">{{ t('transactions.form.account') }}</dt>
              <dd class="text-body text-ink">
                <NuxtLink v-if="canOpen(shown.account)" :to="localePath(`/app/accounts/${shown.account.id}`)" class="inline-flex min-h-11 items-center font-semibold text-primary hover:text-primary-strong"><bdi>{{ shown.account.name }}</bdi></NuxtLink>
                <bdi v-else>{{ shown.account.name }}</bdi>
              </dd>
            </div>
            <div :class="rowClasses">
              <dt class="text-body text-muted">{{ t('transactions.form.day') }}</dt>
              <dd class="text-body text-ink" data-testid="day">{{ formatDate(shown.occurred_on, locale) }}</dd>
            </div>
            <div v-if="!sides && shown.lines.length === 1" class="py-3" data-testid="category">
              <div class="flex flex-wrap items-center justify-between gap-x-4">
                <dt class="text-body text-muted">{{ t('transactions.form.category') }}</dt>
                <dd class="flex items-center gap-2 text-body text-ink">
                  <CategoryIcon v-if="shown.lines[0]!.category" :icon="shown.lines[0]!.category.icon" :color="shown.lines[0]!.category.color" size="sm" />
                  {{ shown.lines[0]!.category?.name ?? t('transactions.no_category') }}
                </dd>
              </div>
              <dd v-if="shown.lines[0]!.note" class="text-body wrap-anywhere text-ink"><bdi>{{ shown.lines[0]!.note }}</bdi></dd>
            </div>
            <div v-else-if="!sides" class="py-3" data-testid="parts">
              <dt class="text-body text-muted">{{ t('transactions.split.into', { count: shown.lines.length }) }}</dt>
              <dd>
                <ul class="mt-1 flex flex-col gap-2">
                  <li v-for="line in shown.lines" :key="line.id" class="flex flex-wrap items-center gap-x-3 text-body text-ink">
                    <CategoryIcon :icon="line.category?.icon" :color="line.category?.color" size="sm" />
                    <span class="min-w-0 flex-1 wrap-anywhere">
                      {{ line.category?.name ?? t('transactions.no_category') }}
                      <span v-if="line.note" class="block text-caption text-muted"><bdi>{{ line.note }}</bdi></span>
                    </span>
                    <UiMoney v-bind="line.amount" class="wrap-anywhere text-row" />
                  </li>
                </ul>
              </dd>
            </div>
            <div v-if="isForeign && !cost" :class="rowClasses" data-testid="worth">
              <dt class="text-body text-muted">{{ t('transactions.facts.worth') }}</dt>
              <dd class="text-end text-body text-ink">
                <UiMoney v-bind="shown.base_amount!" class="wrap-anywhere text-row" />
                <span v-if="rate" class="block text-caption text-muted"><ExchangeRateText v-bind="rate" /></span>
              </dd>
            </div>
            <div v-if="shown.contact" :class="rowClasses" data-testid="contact">
              <dt class="text-body text-muted">{{ t('transactions.form.contact') }}</dt>
              <dd class="text-body text-ink">
                <NuxtLink v-if="can('contacts.view')" :to="localePath(`/app/contacts/${shown.contact.id}`)" class="inline-flex min-h-11 items-center font-semibold text-primary hover:text-primary-strong"><bdi>{{ shown.contact.name }}</bdi></NuxtLink>
                <bdi v-else>{{ shown.contact.name }}</bdi>
              </dd>
            </div>
            <div v-if="projects.length" :class="rowClasses" data-testid="project">
              <dt class="text-body text-muted">{{ t('transactions.form.project') }}</dt>
              <dd class="flex flex-wrap justify-end gap-x-3 text-body text-ink">
                <template v-for="(project, at) in projects" :key="project.id || at">
                  <NuxtLink v-if="project.id && can('projects.view')" :to="localePath(`/app/projects/${project.id}`)" class="inline-flex min-h-11 items-center font-semibold text-primary hover:text-primary-strong"><bdi>{{ project.name }}</bdi></NuxtLink>
                  <bdi v-else>{{ project.name }}</bdi>
                </template>
              </dd>
            </div>
            <div v-if="costCenters.length" :class="rowClasses" data-testid="cost-center">
              <dt class="text-body text-muted">{{ t('transactions.form.cost_center') }}</dt>
              <dd class="flex flex-wrap justify-end gap-x-3 text-body text-ink">
                <template v-for="(one, at) in costCenters" :key="one.id || at">
                  <NuxtLink v-if="one.id && can('cost_centers.view')" :to="localePath(`/app/assets/${one.id}`)" class="inline-flex min-h-11 items-center font-semibold text-primary hover:text-primary-strong"><bdi>{{ one.name }}</bdi></NuxtLink>
                  <bdi v-else>{{ one.name }}</bdi>
                </template>
              </dd>
            </div>
            <div v-for="unit in units" :key="unit.key" :class="rowClasses" :data-testid="unit.key">
              <dt class="text-body text-muted">{{ t(`transactions.form.${unit.key}`) }}</dt>
              <dd class="flex flex-wrap justify-end gap-x-3 text-body text-ink">
                <template v-for="(one, at) in unit.found" :key="one.id || at">
                  <NuxtLink v-if="can(unit.permission)" :to="localePath(unit.to)" class="inline-flex min-h-11 items-center font-semibold text-primary hover:text-primary-strong"><bdi>{{ one.name }}</bdi></NuxtLink>
                  <bdi v-else>{{ one.name }}</bdi>
                </template>
              </dd>
            </div>
            <div v-if="shown.tags.length" :class="rowClasses" data-testid="tags">
              <dt class="text-body text-muted">{{ t('transactions.form.tags') }}</dt>
              <dd class="flex flex-wrap justify-end gap-1.5"><span v-for="tag in shown.tags" :key="tag.id" class="rounded-nav bg-ground px-2.5 py-1 text-caption text-ink">{{ tag.name }}</span></dd>
            </div>
            <div v-if="shown.void_reason" class="py-3" data-testid="void-reason">
              <dt class="text-body text-muted">{{ t('transactions.void.reason') }}<template v-if="shown.voided_at"> · {{ formatDate(shown.voided_at, locale) }}</template></dt>
              <dd class="text-body whitespace-pre-line wrap-anywhere text-ink" dir="auto">{{ shown.void_reason }}</dd>
            </div>
            <div :class="rowClasses">
              <dt class="text-body text-muted">{{ t('transactions.facts.added') }}</dt>
              <dd class="text-end text-body text-ink">
                {{ shown.created_by ? t('transactions.facts.by', { name: isolate(shown.created_by.name), date: formatDateTime(shown.created_at, locale) }) : formatDateTime(shown.created_at, locale) }}
                <span v-if="shown.source !== 'manual'" class="block text-caption text-muted" data-testid="source">{{ t(`transactions.sources.${shown.source}`) }}</span>
              </dd>
            </div>
          </dl>
        </UiCard>

        <AttachmentsPanel v-model:attachments="attachments" type="transaction" :record-id="shown.id" :can="shown.can" :load="loadFiles" />
      </div>
    </div>

    <TransactionReasonDialog
      v-if="asking === 'void'"
      v-model:open="askOpen"
      v-model:reason="reason"
      :title="t('transactions.void.title')"
      :message="t(shown?.type === 'transfer' ? 'transactions.void.text_transfer' : 'transactions.void.text')"
      :pending="ask.pending.value"
      :error="ask.fieldError('reason') ? null : ask.error.value"
      :reason-error="reasonMissing && !reason.trim() ? t('transactions.void.reason_missing') : ask.fieldError('reason')"
      @confirm="confirm"
    />
    <UiConfirmDialog v-else v-model:open="askOpen" :title="t('transactions.remove.title')" :message="t('transactions.remove.text')" :confirm-label="t('transactions.actions.delete')" danger :pending="ask.pending.value" :error="ask.error.value" @confirm="confirm" />
  </div>
</template>
