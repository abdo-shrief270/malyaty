<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Contact } from '#layers/contacts/app/types/contacts'
import type { Milestone, Project } from '#layers/projects/app/types/projects'
import type { TimeEntry } from '#layers/time_tracking/app/types/time'
import type { InvoiceDraftLine, InvoiceDraft } from '../utils/invoices'
import type { InvoiceClient, InvoiceSettings, InvoiceWithItems, SheetData } from '../types/invoicing'

// Writes an invoice, or changes a draft (`invoice`; only what is different is sent). Beside it stands the invoice as the client
// gets it, worked out here from what is typed; after saving, what the API made of it counts.
//
//   start    the project a new one is for, and whether all its hours go on it at once
//   reload   gets the newest version into `invoice`: asked for when a change got no answer or was refused
//   saved    `next` is what the person wanted after it: to keep it, or to send it
//   closed   it is no draft any more; the message says why saving was refused
const props = withDefaults(defineProps<{ invoice?: InvoiceWithItems | null; settings: InvoiceSettings; start?: { project?: string; hours?: boolean }; reload?: () => Promise<void> }>(), {
  invoice: null,
  start: () => ({}),
  reload: undefined,
})
const emit = defineEmits<{ saved: [invoice: InvoiceWithItems, next: 'keep' | 'send']; closed: [message: string] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { can, capabilities } = useCapabilities()
const { current: workspace } = useWorkspaces()
const { today } = useExchangeRates()
const { duration, money } = useWorkText()
const senderOf = useInvoiceSender()
const stillHere = useStillHere()
const form = useFormSubmit()
const sender = useOncePost()
const id = useId()
const element = useTemplateRef<HTMLFormElement>('element')

const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const draft = reactive<InvoiceDraft>(
  props.invoice
    ? invoiceDraftOf(props.invoice, props.settings, today.value)
    : {
        contact: null,
        project: null,
        issued_on: today.value,
        due_on: usualDueDay(today.value, props.settings),
        language: props.settings.default_language,
        currency: base.value,
        lines: [newInvoiceLine()],
        discount: null,
        notes: props.settings.default_notes ?? '',
      },
)
const currency = computed(() => draft.currency ?? base.value)
const discountWrong = ref(false)

// --- what somebody typed --------------------------------------------------------------------------------------------------
const saved = ref(false)
const filled = ref(invoiceDraftContent(draft))
const isDirty = computed(() => !saved.value && (discountWrong.value || invoiceDraftContent(draft) !== filled.value))
const guard = useUnsavedGuard(() => isDirty.value)
/** Changes that nobody typed do not count as typing. */
function quietly(change: () => void): void {
  const wasClean = !isDirty.value
  change()
  if (wasClean) filled.value = invoiceDraftContent(draft)
}
// Which day it is in the workspace is the API's to say, and it can take a moment.
watch(today, (now, before) => {
  if (draft.issued_on === before && !props.invoice?.issued_on) quietly(() => (draft.issued_on = now))
})
watch(
  () => draft.issued_on,
  (now, before) => {
    if (draft.due_on === usualDueDay(before, props.settings) && !props.invoice?.due_on) quietly(() => (draft.due_on = usualDueDay(now, props.settings) || draft.due_on))
  },
  { flush: 'sync' },
)

// --- the client and the project ---------------------------------------------------------------------------------------------
const work = useProjectWork(
  () => draft.lines,
  () => props.invoice,
)
const takenOff = ref(false)
/** The client of the project: another one means that it is not for this project. */
let projectClient = props.invoice?.project ? props.invoice.contact.id : null
/** Lines of one project cannot go on an invoice for another. */
function dropWork(): void {
  const kept = draft.lines.filter((line) => !line.milestone && !line.time.length)
  takenOff.value = kept.length < draft.lines.length
  draft.lines = kept.length ? kept : [newInvoiceLine()]
}
function onProject(project: Project | null): void {
  dropWork()
  projectClient = project?.contact.id ?? null
  if (project) {
    draft.contact = { ...project.contact }
    draft.currency = project.currency
  }
  void work.load(project?.id ?? null)
}
watch(
  () => draft.contact?.id,
  (now) => {
    if (!draft.project || now === projectClient) return
    draft.project = null
    onProject(null)
  },
)

const client = shallowRef<InvoiceClient | null>(props.invoice?.to ?? null)
watch(
  () => draft.contact,
  async (now) => {
    if (!now) return void (client.value = null)
    if (now.id === props.invoice?.contact.id) return void (client.value = props.invoice.to)
    client.value = { name: now.name, email: null, phone: null }
    if (!can('contacts.view')) return
    try {
      const { data } = await api.get<ApiData<Contact>>(`/contacts/${now.id}`)
      if (draft.contact?.id === now.id && stillHere()) client.value = { name: data.name, email: data.email, phone: data.phone }
    } catch {
      // The preview does without them.
    }
  },
)

onMounted(async () => {
  const wanted = props.invoice?.project?.id ?? props.start.project
  if (!wanted) return
  await Promise.all([work.load(wanted), ready()])
  const found = work.project.value
  if (props.invoice || !found || !stillHere() || draft.project || draft.contact) return
  projectClient = found.contact.id
  quietly(() => {
    draft.project = { id: found.id, name: found.name }
    draft.contact = { ...found.contact }
    draft.currency = found.currency
    if (props.start.hours) addTime(work.hours.value, false)
  })
})

// --- the lines ---------------------------------------------------------------------------------------------------------------
const lineField = (key: number): HTMLElement | null => element.value?.querySelector<HTMLElement>(`[data-line="${key}"] textarea`) ?? null
async function put(lines: InvoiceDraftLine[], focus = true): Promise<void> {
  // The empty line a new invoice starts with has done its work.
  draft.lines = [...(draft.lines.length === 1 && isBlankLine(draft.lines[0]!) ? [] : draft.lines), ...lines]
  await nextTick()
  if (focus) lineField(lines[0]!.key)?.focus()
}
const isFull = computed(() => draft.lines.length >= MAX_INVOICE_LINES)
const stagesOpen = ref(false)
const hoursOpen = ref(false)
const addStage = (stage: Milestone): void => void put([newInvoiceLine({ description: stage.title, price: stage.amount.amount, milestone: stage.id })])

const { word, ready } = useSheetText(() => draft.language)
async function onHours(entries: readonly TimeEntry[]): Promise<void> {
  await ready()
  addTime(entries)
}
/** How many time entries still fit. */
const timeRoom = computed(() => Math.max(0, MAX_INVOICE_TIME - draft.lines.reduce((sum, line) => sum + line.time.length, 0)))
/** One line for hours: the oldest that still fit. What is left over is still offered, with the reason. */
function addTime(entries: readonly TimeEntry[], focus = true): void {
  const part = [...entries].sort((a, b) => a.worked_on.localeCompare(b.worked_on)).slice(0, timeRoom.value)
  if (!part.length) return
  const [from, to] = [part[0]!, part.at(-1)!].map((entry) => formatDate(entry.worked_on, draft.language))
  const line = newInvoiceLine({
    description: [word('invoices.form.hours_name', { project: part[0]!.project.name }), from === to ? from : word('invoices.form.hours_days', { from: from!, to: to! })].join('\n'),
    quantity: quantityText(hoursOf(part.reduce((sum, entry) => sum + entry.minutes, 0))),
    price: work.project.value?.hourly_rate?.amount ?? null,
    time: part.map((entry) => entry.id),
  })
  void put([line], focus)
}
async function removeLine(at: number): Promise<void> {
  draft.lines = draft.lines.filter((_line, index) => index !== at)
  await nextTick()
  const near = draft.lines[at] ?? draft.lines[at - 1]
  if (near) lineField(near.key)?.focus()
  else element.value?.querySelector<HTMLElement>('[data-testid="add-line"]')?.focus()
}

// --- what it comes to ----------------------------------------------------------------------------------------------------------
const amounts = computed(() => draft.lines.map(invoiceLineAmount))
const subtotal = computed(() => sumOfAmounts(amounts.value.map((amount) => amount ?? 0)))
const total = computed(() => Math.max(0, (subtotal.value ?? 0) - (draft.discount ?? 0)))
const sheet = computed<SheetData>(() => ({
  number: props.invoice?.number ?? props.settings.next_number_text,
  status: 'draft',
  language: draft.language,
  currency: currency.value,
  issued_on: draft.issued_on,
  due_on: draft.due_on,
  from: props.invoice?.from ?? senderOf(props.settings),
  to: client.value,
  items: draft.lines.map((line, at) => {
    const quantity = readQuantity(line.quantity)
    return { description: line.description, quantity: quantity === null ? '' : quantityText(quantity), unit: line.price, amount: amounts.value[at]! }
  }),
  subtotal: subtotal.value ?? 0,
  discount: draft.discount ?? 0,
  total: total.value,
  paid: 0,
  notes: draft.notes,
}))
const logo = computed(() => props.settings.logo?.download_url)

// --- what is wrong ----------------------------------------------------------------------------------------------------------------
const checked = ref<'keep' | 'send' | null>(null)
const incomplete = reactive({ issued_on: false, due_on: false })
watch(() => draft.issued_on, () => (incomplete.issued_on = false))
watch(() => draft.due_on, () => (incomplete.due_on = false))
const isDay = (name: 'issued_on' | 'due_on'): boolean => !incomplete[name] && isDueDay(draft[name])

const problems = computed(() => ({
  contact: draft.contact ? null : t('invoices.form.missing.client'),
  currency: draft.currency ? null : t('invoices.form.missing.currency'),
  issued_on: isDay('issued_on') ? null : t('transactions.form.missing.day'),
  due_on: !isDay('due_on') ? t('transactions.form.missing.day') : draft.due_on < draft.issued_on && isDay('issued_on') ? t('invoices.form.missing.before') : null,
  discount: discountWrong.value ? t('currency.money.number') : (draft.discount ?? 0) > (subtotal.value ?? 0) ? t('invoices.form.missing.discount') : null,
  lines: !draft.lines.length ? t('invoices.form.missing.line') : draft.lines.length > MAX_INVOICE_LINES ? t('invoices.form.missing.many') : null,
  total: subtotal.value === null ? t('invoices.form.missing.large') : checked.value === 'send' && !total.value ? t('invoices.form.missing.zero') : null,
}))
const taken = ref(false)
type LineProblems = Partial<Record<'description' | 'quantity' | 'price' | 'line', string | null>>
const lineProblems = computed<LineProblems[]>(() =>
  draft.lines.map((line) => {
    const text = tidyLines(line.description)
    const quantity = readQuantity(line.quantity)
    return {
      description: !text ? t('invoices.form.missing.description') : text.split('\n').length > 2 ? t('invoices.form.missing.two_lines') : null,
      quantity: quantity === null ? t('invoices.form.missing.quantity') : null,
      price: line.wrong ? t('currency.money.number') : line.price === null ? t('invoices.form.missing.price') : line.price > MAX_INVOICE_AMOUNT || (quantity !== null && lineAmount(quantity, line.price) === null) ? t('invoices.form.missing.large') : null,
    }
  }),
)
const ofLine = (at: number, ...names: string[]): string | undefined => names.map((name) => form.fieldError(`items.${at}.${name}`)).find(Boolean)
const shownLineProblems = computed<LineProblems[]>(() =>
  draft.lines.map((line, at) => {
    const own: LineProblems = checked.value ? lineProblems.value[at]! : {}
    return {
      description: own.description ?? ofLine(at, 'description'),
      quantity: own.quantity ?? ofLine(at, 'quantity'),
      price: own.price ?? ofLine(at, 'unit_amount', 'unit_amount.amount', 'unit_amount.currency'),
      line: taken.value && work.isTaken(line) ? t(line.milestone ? 'invoices.form.taken.stage' : 'invoices.form.taken.hours') : ofLine(at, 'milestone_id', 'time_entry_ids'),
    }
  }),
)
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const shownNames = /^(contact_id|project_id|currency|issued_on|due_on|language|notes|discount(\..+)?|items\.\d+\.(description|quantity|unit_amount(\.amount|\.currency)?|milestone_id|time_entry_ids))$/
const otherError = computed(() => {
  if (form.errorCode.value === 'forbidden' && draft.lines.some((line) => line.milestone)) return t('invoices.form.stage_forbidden')
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shownNames.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input:not(:disabled)'))?.focus()
}
watch(() => [draft.lines.length, draft.project?.id], () => {
  // What the API said about line 3 is not about the line that is third now.
  form.clear()
})

// --- saving ------------------------------------------------------------------------------------------------------------------------
const lostChange = ref(false)
const input = () => invoiceInput(draft, props.settings, today.value, props.invoice ?? undefined)
const changesTo = (invoice: InvoiceWithItems) => invoiceChanges(input(), invoiceInput(invoiceDraftOf(invoice, props.settings, today.value), props.settings, today.value, invoice))

async function change(invoice: InvoiceWithItems): Promise<InvoiceWithItems> {
  const changes = changesTo(invoice)
  if (!Object.keys(changes).length) return invoice
  try {
    return (await api.patch<ApiData<InvoiceWithItems>>(`/invoices/${invoice.id}`, changes)).data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.invoice && !Object.keys(changesTo(props.invoice)).length) return props.invoice
    }
    lostChange.value = isAnswerLost(cause)
    throw cause
  }
}

async function save(next: 'keep' | 'send'): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = next
  taken.value = lostChange.value = false
  for (const name of ['issued_on', 'due_on'] as const) incomplete[name] = element.value?.querySelector<HTMLInputElement>(`[name="${name}"]`)?.validity?.badInput ?? false
  if (Object.values(problems.value).some(Boolean) || lineProblems.value.some((line) => Object.values(line).some(Boolean))) return toFirstError()
  const { ok, value } = await form.run(async () => (props.invoice ? change(props.invoice) : (await sender.post<ApiData<InvoiceWithItems>>('/invoices', input())).data))
  if (!stillHere()) return
  if (!ok) {
    const code = form.errorCode.value ?? ''
    if (props.invoice && !props.invoice.can.update) {
      saved.value = true
      return emit('closed', form.error.value ?? '')
    }
    if (['work_already_invoiced', 'milestone_has_payments', 'validation_failed', 'forbidden'].includes(code) && draft.project) {
      await work.load(draft.project.id)
      taken.value = ['work_already_invoiced', 'milestone_has_payments'].includes(code)
    }
    return toFirstError()
  }
  saved.value = true
  emit('saved', value, next)
}
/** Somebody looked, and it is not there. */
function saveAsNew(): void {
  sender.renew()
  void save(checked.value ?? 'keep')
}

const languages = computed(() => (['ar', 'en'] as const).map((value) => ({ value, label: t(`invoices.languages.${value}`) })))
const dayClasses = 'min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink'
const readyText = computed(() => {
  const name = draft.project?.name ?? ''
  return work.readyWorth.value ? t('invoices.form.ready_worth', { project: isolate(name), amount: money(work.readyWorth.value) }) : name
})
const cardTotal = computed(() => ({ amount: total.value, currency: currency.value }))
</script>

<template>
  <div data-testid="invoice-editor">
    <UiPageHeader :title="t(invoice ? 'invoices.form.edit_title' : 'invoices.add')">
      <template #actions>
        <UiButton variant="secondary" class="max-lg:hidden" :disabled="form.pending.value" data-testid="save-draft" @click="save('keep')">{{ t('invoices.form.save') }}</UiButton>
        <UiButton icon="send" class="max-lg:hidden" :loading="form.pending.value" data-testid="save-send" @click="save('send')">{{ t('invoices.form.review') }}</UiButton>
      </template>
    </UiPageHeader>

    <div class="grid items-start gap-[22px] lg:grid-cols-[minmax(0,6fr)_minmax(0,5fr)]">
      <form :id="id" ref="element" class="flex min-w-0 flex-col gap-[22px]" novalidate autocomplete="off" data-testid="invoice-form" @submit.prevent="save('keep')">
        <UiCard :title="t('invoices.form.who')">
          <div class="grid items-start gap-[14px] sm:grid-cols-6">
            <ContactPicker v-model="draft.contact" class="sm:col-span-3" :label="t('invoices.form.client')" flow="in" role="client" required :error="problem('contact', 'contact_id')" />
            <ProjectPicker v-if="work.seesProject.value || draft.project" v-model="draft.project" class="sm:col-span-3" :label="t('invoices.form.project')" :error="form.fieldError('project_id')" @choose="onProject" />
            <UiField v-for="name in (['issued_on', 'due_on'] as const)" :key="name" v-slot="{ id: field, describedBy, invalid: isWrong }" class="sm:col-span-2" :label="t(name === 'issued_on' ? 'invoices.form.date' : 'invoices.form.pay_by')" :error="problem(name, name)">
              <input :id="field" v-model="draft[name]" type="date" :name="name" :min="FIRST_DUE_DAY" :max="LAST_DUE_DAY" :aria-describedby="describedBy" :aria-invalid="isWrong || undefined" :class="[dayClasses, isWrong ? 'border-danger' : 'border-muted/70']">
            </UiField>
            <UiSelect v-model="draft.language as string" class="sm:col-span-2" :label="t('invoices.form.language')" :options="languages" name="language" :error="form.fieldError('language')" />
            <CurrencyPicker v-if="!draft.project" v-model="draft.currency" class="sm:col-span-3" :label="t('invoices.form.currency')" name="currency" required :error="problem('currency', 'currency')" />
          </div>
        </UiCard>

        <UiCard :title="t('invoices.form.what')">
          <div class="flex flex-col gap-[14px]">
            <UiNotice v-if="takenOff" data-testid="taken-off">{{ t('invoices.form.taken_off') }}</UiNotice>
            <InvoiceLine v-for="(line, at) in draft.lines" :key="line.key" v-model:line="draft.lines[at]!" :number="at + 1" :currency="currency" :problems="shownLineProblems[at]!" @remove="removeLine(at)" />
            <UiNotice v-if="problem('lines', 'items')" kind="danger" data-testid="no-lines">{{ problem('lines', 'items') }}</UiNotice>

            <div v-if="draft.project && work.readyMinutes.value && !isFull" class="flex flex-wrap items-center gap-x-[14px] gap-y-2.5 rounded-tile bg-primary-soft px-4 py-3.5" data-testid="ready">
              <div class="min-w-0 flex-[1_1_220px]">
                <p class="text-body font-semibold text-ink">{{ t('invoices.form.ready', { time: duration(work.readyMinutes.value) }) }}</p>
                <p class="text-caption break-words text-ink" data-testid="ready-about">{{ timeRoom ? readyText : t('invoices.form.time_full') }}</p>
              </div>
              <UiButton v-if="timeRoom" size="sm" data-testid="add-ready" @click="onHours(work.hours.value)">{{ t('invoices.form.add_ready') }}</UiButton>
            </div>
            <UiNotice v-if="work.error.value" kind="attention" data-testid="work-failed">
              {{ t('invoices.form.work_failed') }}
              <template #action><UiButton variant="secondary" size="sm" @click="work.load(draft.project?.id ?? start.project ?? null)">{{ t('states.retry') }}</UiButton></template>
            </UiNotice>

            <div class="flex flex-wrap gap-2.5">
              <UiButton variant="secondary" icon="plus" :disabled="isFull" data-testid="add-line" @click="put([newInvoiceLine()])">{{ t('invoices.form.add_line') }}</UiButton>
              <template v-if="draft.project">
                <UiButton v-if="work.mayAddStage.value" variant="secondary" icon="flag" :disabled="isFull || !work.project.value" data-testid="add-stage" @click="stagesOpen = true">{{ t('invoices.form.add_stage') }}</UiButton>
                <UiButton v-if="work.seesTime.value" variant="secondary" icon="clock" :disabled="isFull || !timeRoom || work.pending.value" data-testid="add-hours" @click="hoursOpen = true">{{ t('invoices.form.add_hours') }}</UiButton>
              </template>
            </div>
          </div>
        </UiCard>

        <UiCard as="div">
          <div class="grid items-start gap-[14px] sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
            <MoneyInput v-model="draft.discount" v-model:invalid="discountWrong" :currency="currency" :label="t('invoices.form.discount')" name="discount" :error="problem('discount', 'discount', 'discount.amount', 'discount.currency')" />
            <InvoiceText v-model="draft.notes" :label="t('invoices.form.note')" name="notes" :max="1000" :rows="1" :error="form.fieldError('notes')" />
          </div>
        </UiCard>

        <InvoiceStages v-model:open="stagesOpen" :stages="work.stages.value" @choose="addStage" />
        <InvoiceHours v-model:open="hoursOpen" :entries="work.hours.value" :room="timeRoom" @choose="onHours($event)" />
      </form>

      <UiCard as="aside" :title="t('invoices.form.preview')" class="lg:sticky lg:top-6 max-lg:[&>header]:hidden">
        <div class="flex flex-col gap-[14px]">
          <InvoiceSheet class="max-lg:hidden" :sheet="sheet" :logo="logo" />
          <div class="flex flex-wrap items-center justify-between gap-3">
            <span class="text-body font-semibold text-ink">{{ t('invoices.form.total') }}</span>
            <UiMoney v-bind="cardTotal" class="text-stat-lg font-extrabold! text-ink wrap-anywhere" data-testid="total" />
          </div>
          <div aria-live="polite" class="flex flex-col gap-3 empty:hidden">
            <UiNotice v-if="problem('total')" kind="danger" data-testid="total-problem">{{ problem('total') }}</UiNotice>
            <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" to="/app/invoices?show=drafts" words="invoices.unsure.new" @again="saveAsNew" />
            <UiNotice v-if="lostChange" kind="attention" data-testid="change-unsure">{{ t('transactions.unsure.change') }}</UiNotice>
            <UiNotice v-else-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
          </div>
          <div class="flex flex-wrap gap-3 lg:hidden">
            <UiButton icon="send" :loading="form.pending.value" data-testid="save-send-below" @click="save('send')">{{ t('invoices.form.review') }}</UiButton>
            <UiButton variant="secondary" :disabled="form.pending.value" data-testid="save-draft-below" @click="save('keep')">{{ t('invoices.form.save') }}</UiButton>
          </div>
        </div>
      </UiCard>
    </div>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
