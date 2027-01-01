<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { CalendarFeed, CalendarInclude } from '../../../types/calendar'

// Addresses a phone calendar reads what is planned from. One is shown when it is made and never again: whoever has it can
// read the calendar. Amounts are off until somebody wants them in it.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const toasts = useToasts()
const labels = useLabels()
const { can } = useCapabilities()
const stillHere = useStillHere()
useHead({ title: () => t('calendar.phone.title') })

const canView = computed(() => can('calendar.view'))
const canMake = computed(() => can('calendar.create'))
const list = useRecord<CalendarFeed[]>(async () => (canView.value ? (await api.get<ApiData<CalendarFeed[]>>('/calendar-feeds')).data : []))
const feeds = computed(() => list.data.value ?? [])

// --- a new one -----------------------------------------------------------------------------------------------------------
const all: CalendarInclude[] = ['in', 'out', 'dues']
const fresh = () => ({ name: t('app.name'), in: true, out: true, dues: true, amounts: false })
const draft = reactive(fresh())
const form = useFormSubmit()
const checked = ref(false)
const include = computed(() => all.filter((what) => draft[what]))
const nameProblem = computed(() => (checked.value && !draft.name.trim() ? t('calendar.phone.missing_name') : form.fieldError('name')))
const includeProblem = computed(() => (checked.value && !include.value.length ? t('calendar.phone.missing_include') : form.fieldError('include')))
/** An address that may have been made, and that nobody can see any more. */
const lostName = ref<string | null>(null)
const made = shallowRef<{ feed: CalendarFeed; url: string } | null>(null)
const isCopied = ref(false)

async function make(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  lostName.value = null
  const input = { name: draft.name.trim(), include: include.value, shows_amounts: draft.amounts }
  if (!input.name || !input.include.length) return
  let isLost = false
  const { ok, value } = await form.run(async () => {
    try {
      return await api.post<{ data: CalendarFeed; meta: { url: string } }>('/calendar-feeds', input)
    } catch (cause) {
      isLost = isAnswerLost(cause)
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) {
    if (!isLost) return
    form.clear()
    lostName.value = input.name
    return list.refresh()
  }
  made.value = { feed: value.data, url: value.meta.url }
  list.set([value.data, ...feeds.value.filter((feed) => feed.id !== value.data.id)])
  isCopied.value = false
  await nextTick()
  document.querySelector<HTMLElement>('[data-testid="feed-ready"]')?.focus()
}
const webcal = computed(() => made.value?.url.replace(/^https?:/, 'webcal:'))
async function copy(): Promise<void> {
  try {
    await navigator.clipboard.writeText(made.value!.url)
    isCopied.value = true
    toasts.success(t('calendar.phone.ready.copied'))
  } catch {
    toasts.error(t('calendar.phone.ready.not_copied'))
  }
}
function finish(): void {
  made.value = null
  Object.assign(draft, fresh())
  checked.value = false
  void keepFocus('[data-testid="feed-form"] input')
}
const selectAll = (event: FocusEvent): void => (event.target as HTMLInputElement).select()

// --- the ones there are --------------------------------------------------------------------------------------------------
const aboutFeed = (feed: CalendarFeed): string => [
  labels.list(all.filter((what) => feed.include.includes(what)).map((what) => t(`calendar.phone.short.${what}`))),
  t(feed.shows_amounts ? 'calendar.phone.with_amounts' : 'calendar.phone.without_amounts'),
  t('calendar.phone.made', { date: formatDate(feed.created_at, locale.value) }),
].join(' · ')
const leaving = shallowRef<CalendarFeed | null>(null)
const isAsking = ref(false)
const revoking = useFormSubmit()
function ask(feed: CalendarFeed): void {
  leaving.value = feed
  revoking.clear()
  isAsking.value = true
}
async function revoke(): Promise<void> {
  const { id } = leaving.value!
  const giveBack = rowPlace('data-feed', id, '[data-testid="feeds"]')
  const { ok } = await revoking.run(async () => {
    try {
      await api.delete(`/calendar-feeds/${id}`)
    } catch (cause) {
      if (isApiError(cause) && cause.status === 404) return
      if (!isAnswerLost(cause)) throw cause
      await list.refresh()
      if (list.stale.value || feeds.value.some((feed) => feed.id === id)) throw cause
    }
  })
  if (!ok || !stillHere()) return
  isAsking.value = false
  if (made.value?.feed.id === id) made.value = null
  list.set(feeds.value.filter((feed) => feed.id !== id))
  toasts.success(t('calendar.phone.revoked'))
  await giveBack()
}

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await list.load()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="localePath('/app/calendar')" :label="t('calendar.title')" />
    <UiPageHeader :title="t('calendar.phone.title')" />
    <SettingsNoAccess v-if="!canView" />
    <div v-else class="flex max-w-2xl flex-col gap-[22px]">
      <p class="text-body text-muted">{{ t('calendar.phone.text') }}</p>

      <UiCard v-if="made" class="outline-none" tabindex="-1" :title="t('calendar.phone.ready.title')" :description="t('calendar.phone.ready.text')" data-testid="feed-ready">
        <div class="flex flex-col gap-4">
          <UiField v-slot="{ id }" :label="t('calendar.phone.ready.label')">
            <input :id="id" :value="made.url" readonly dir="ltr" class="min-h-11 w-full rounded-field border border-muted/70 bg-ground px-4 text-body text-ink" data-testid="feed-url" @focus="selectAll">
          </UiField>
          <div class="flex flex-wrap gap-2.5">
            <a :href="webcal" class="inline-flex min-h-11 items-center gap-2 rounded-full bg-primary px-5 text-button text-white hover:bg-primary-strong" data-testid="feed-open"><UiIcon name="calendar-plus" :size="19" />{{ t('calendar.phone.ready.open') }}</a>
            <UiButton variant="secondary" icon="copy" data-testid="feed-copy" @click="copy">{{ t('calendar.phone.ready.copy') }}</UiButton>
          </div>
          <p class="text-caption text-muted">{{ t('calendar.phone.ready.how') }}</p>
          <div><UiButton variant="secondary" size="sm" data-testid="feed-done" @click="finish">{{ t('calendar.phone.ready.done') }}</UiButton></div>
        </div>
      </UiCard>
      <UiCard v-else-if="canMake">
        <form class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="feed-form" @submit.prevent="make">
          <UiInput v-model="draft.name" name="name" :label="t('calendar.phone.name')" :maxlength="100" required :error="nameProblem" />
          <fieldset class="min-w-0">
            <legend class="text-caption font-semibold text-ink">{{ t('calendar.phone.include') }}</legend>
            <UiCheckbox v-for="what in all" :key="what" v-model="draft[what]" :name="`include-${what}`" :label="t(`calendar.phone.${what}`)" />
            <p v-if="includeProblem" class="text-caption text-danger" role="alert" data-testid="include-problem">{{ includeProblem }}</p>
          </fieldset>
          <div>
            <UiSwitch v-model="draft.amounts" :label="t('calendar.phone.amounts')" data-testid="feed-amounts" />
            <p class="text-caption text-muted">{{ t('calendar.phone.amounts_why') }}</p>
          </div>
          <UiNotice v-if="lostName" kind="attention" data-testid="feed-lost">{{ t('calendar.phone.lost', { name: isolate(lostName) }) }}</UiNotice>
          <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
          <div><UiButton type="submit" icon="calendar-plus" :loading="form.pending.value" data-testid="feed-make">{{ t('calendar.phone.make') }}</UiButton></div>
        </form>
      </UiCard>

      <UiCard class="outline-none" tabindex="-1" :title="t('calendar.phone.list')" data-testid="feeds">
        <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!feeds.length" :empty-message="t('calendar.phone.none')" @retry="retry">
          <UiNotice v-if="list.stale.value" kind="attention" data-testid="feeds-stale">
            {{ t('contacts.stale') }}
            <template #action><UiButton variant="secondary" size="sm" @click="list.refresh()">{{ t('states.retry') }}</UiButton></template>
          </UiNotice>
          <UiList>
            <UiListRow v-for="feed in feeds" :key="feed.id" :caption="aboutFeed(feed)" :data-feed="feed.id">
              <template #title><bdi>{{ feed.name }}</bdi></template>
              <template v-if="feed.can.delete" #end>
                <UiButton variant="secondary" size="sm" :aria-label="t('calendar.phone.revoke_of', { name: isolate(feed.name) })" data-testid="feed-revoke" @click="ask(feed)">{{ t('calendar.phone.revoke') }}</UiButton>
              </template>
            </UiListRow>
          </UiList>
          <p class="pt-2 text-caption text-muted" data-testid="feeds-password">{{ t('calendar.phone.password') }}</p>
        </UiAsync>
      </UiCard>
    </div>
    <UiConfirmDialog v-model:open="isAsking" :title="t('calendar.phone.revoke_title', { name: isolate(leaving?.name) })" :message="t('calendar.phone.revoke_text')" :confirm-label="t('calendar.phone.revoke')" danger :pending="revoking.pending.value" :error="revoking.error.value" @confirm="revoke" />
  </div>
</template>
