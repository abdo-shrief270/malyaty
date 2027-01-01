<script setup lang="ts">
import type { AdminAnnouncement } from '../../types/announcements'
import type { ApiData, ApiPage } from '~/types/api'

// The line at the top of the app (GET /admin/announcements): write one, see it as people will, and what became of the others.
// Times are typed and shown in the time zone of this browser.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const pageName = useAnnouncementPageName()
const api = useAdminApi()
const toasts = useToasts()

useHead({ title: () => t('admin.nav.announcements') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const list = useCursorList<AdminAnnouncement>((cursor) => api.get<ApiPage<AdminAnnouncement>>('/announcements', { query: { cursor, limit: 25 } }))
const found = (id: string | undefined): AdminAnnouncement | undefined => list.items.value.find((item) => item.id === id)
const replace = (next: AdminAnnouncement): void => void (list.items.value = list.items.value.map((item) => (item.id === next.id ? next : item)))
const without = (id: string): void => void (list.items.value = list.items.value.filter((item) => item.id !== id))

// --- what is typed ----------------------------------------------------------------------------------------------------
type Draft = Record<'text_ar' | 'text_en' | 'audience' | 'opens' | 'starts_at' | 'ends_at', string>

const typed = (item: AdminAnnouncement | null): Draft => ({
  text_ar: item?.text_ar ?? '',
  text_en: item?.text_en ?? '',
  audience: item?.audience ?? 'all',
  opens: item?.opens ?? '',
  starts_at: toMomentField(item?.starts_at ?? null),
  ends_at: toMomentField(item?.ends_at ?? null),
})
/** One line: what the API takes, also of text that was pasted. */
const oneLine = (text: string): string => text.replace(/[\p{Cc}\p{Zl}\p{Zp}]+/gu, ' ').trim()

/** The one that is being changed; null for a new one. */
const editing = shallowRef<AdminAnnouncement | null>(null)
const draft = reactive(typed(null))
const keys = Object.keys(draft) as (keyof Draft)[]
const changed = computed(() => {
  const before = typed(editing.value)
  return keys.filter((key) => draft[key] !== before[key])
})
const guard = useUnsavedGuard(() => changed.value.length > 0)

/** Another state of what the form is about: what was not touched follows it. */
function adopt(next: AdminAnnouncement | null): void {
  const [before, now] = [typed(editing.value), typed(next)]
  for (const key of keys) if (draft[key] === before[key]) draft[key] = now[key]
  editing.value = next
}
function open(item: AdminAnnouncement | null): void {
  editing.value = item
  Object.assign(draft, typed(item))
  errors.value = {}
  lost.value = false
  orphaned.value = false
  save.clear()
}

// --- saving -----------------------------------------------------------------------------------------------------------
const save = useAdminAction()
const errors = ref<Partial<Draft>>({})
const lost = ref(false)
/** Somebody deleted it while it was being changed here. */
const orphaned = ref(false)
const failure = computed(() => (lost.value ? t('announcements.admin.lost') : orphaned.value ? t('announcements.admin.orphaned') : save.error.value))
const errorOf = (key: keyof Draft): string | undefined => errors.value[key] ?? save.fieldError(key)
const form = useTemplateRef<HTMLFormElement>('form')
const sending = ref<'publish' | 'draft' | null>(null)

function problems(publish: boolean): Partial<Draft> {
  const wrong: Partial<Draft> = {}
  const [ar, en] = [oneLine(draft.text_ar), oneLine(draft.text_en)]
  if (publish && !ar) wrong.text_ar = t('announcements.admin.errors.text')
  if (publish && !en) wrong.text_en = t('announcements.admin.errors.text')
  if (!publish && !ar && !en) wrong.text_ar = t('announcements.admin.errors.any_text')
  for (const key of ['starts_at', 'ends_at'] as const) if (isDateHalfTyped(form.value, key)) wrong[key] = t('announcements.admin.errors.moment')
  const [from, until] = [fromMomentField(draft.starts_at), fromMomentField(draft.ends_at)]
  if (!wrong.ends_at && until && from && until <= from) wrong.ends_at = t('announcements.admin.errors.order')
  else if (!wrong.ends_at && publish && until && (!isPublished.value || changed.value.includes('ends_at')) && until <= new Date().toISOString()) wrong.ends_at = t('announcements.admin.errors.past')
  return wrong
}

async function submit(publish: boolean): Promise<void> {
  if (busy.value) return
  lost.value = false
  orphaned.value = false
  save.clear()
  errors.value = problems(publish)
  if (!Object.keys(errors.value).length) await send(publish)
  await nextTick()
  const wrong = form.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong) wrong.focus()
  else await giveFocusBack()
}

async function send(publish: boolean): Promise<void> {
  const item = editing.value
  const all: Record<keyof Draft, string | null> = {
    text_ar: oneLine(draft.text_ar) || null,
    text_en: oneLine(draft.text_en) || null,
    audience: draft.audience,
    opens: draft.opens || null,
    starts_at: fromMomentField(draft.starts_at),
    ends_at: fromMomentField(draft.ends_at),
  }
  // Only what was changed: the seconds of a moment, for one, are not in the form.
  const body = { ...(item ? Object.fromEntries(changed.value.map((key) => [key, all[key]])) : all), ...(publish === item?.is_published ? {} : { is_published: publish }) }
  const sent = { ...draft }
  sending.value = publish ? 'publish' : 'draft'
  let missing = false
  const { ok, value } = await save.run(async () => {
    try {
      return item ? await api.patch<ApiData<AdminAnnouncement>>(`/announcements/${item.id}`, body) : await api.post<ApiData<AdminAnnouncement>>('/announcements', body)
    } catch (cause) {
      lost.value = isAnswerLost(cause)
      missing = isApiError(cause) && cause.status === 404
      throw cause
    }
  }, t(publish ? 'announcements.admin.about.publish' : 'announcements.admin.about.draft'))
  sending.value = null

  if (ok) {
    if (item) replace(value.data)
    else list.items.value = [value.data, ...list.items.value]
    done(value.data, sent)
    toasts.success(t(`announcements.admin.done.${!publish ? 'draft' : item?.is_published ? 'saved' : value.data.state === 'planned' ? 'planned' : 'published'}`))
  } else if (missing) {
    without(item!.id)
    adoptNothing()
  } else if (lost.value) {
    await list.reload()
    const now = found(item?.id)
    if (now) adopt(now)
  }
}
/** The form is free for the next one, unless it was typed on while it was sent: that is a change of what is saved now. */
function done(saved: AdminAnnouncement, sent: Draft): void {
  if (keys.every((key) => draft[key] === sent[key])) return open(null)
  const now = typed(saved)
  for (const key of keys) if (draft[key] === sent[key]) draft[key] = now[key]
  editing.value = saved
}
/** What was typed stays, as a new one. */
function adoptNothing(): void {
  editing.value = null
  orphaned.value = true
}

// --- the others -------------------------------------------------------------------------------------------------------
async function change(item: AdminAnnouncement): Promise<void> {
  await guard.attempt(() => {
    open(item)
    void nextTick(() => {
      form.value?.closest('section')?.scrollIntoView({ block: 'start' })
      form.value?.querySelector('textarea')?.focus({ preventScroll: true })
    })
  })
}
async function stop(): Promise<void> {
  await guard.attempt(() => open(null))
  await giveFocusBack()
}

const end = useAdminAction()
const ending = ref<string | null>(null)
/** What became of it when it did not end, or nobody knows. */
const endFailure = ref<string | null>(null)
async function endNow(item: AdminAnnouncement): Promise<void> {
  if (busy.value) return
  ending.value = item.id
  endFailure.value = null
  let isLost = false
  const giveBack = rowPlace('data-announcement-id', item.id, 'main')
  const { ok, value } = await end.run(async () => {
    try {
      return await api.patch<ApiData<AdminAnnouncement>>(`/announcements/${item.id}`, { ends_now: true })
    } catch (cause) {
      isLost = isAnswerLost(cause)
      throw cause
    }
  }, t('announcements.admin.about.end'))
  ending.value = null
  if (ok) {
    replace(value.data)
    if (editing.value?.id === item.id) adopt(value.data)
    if (value.data.state === 'ended') toasts.success(t('announcements.admin.done.ended'))
    else endFailure.value = t('announcements.admin.not_ended')
  } else {
    const isRefused = end.errorCode.value === 'validation_failed'
    if (isLost || isRefused || end.errorCode.value === 'not_found') await list.reload()
    const now = found(item.id)
    // Somebody made it a draft meanwhile, which cannot end and is seen by nobody.
    if (isRefused && now?.state === 'draft') {
      if (editing.value?.id === item.id) adopt(now)
      toasts.success(t('announcements.admin.done.is_draft'))
    } else endFailure.value = isLost ? t('announcements.admin.end_lost') : isRefused ? t('announcements.admin.not_ended') : end.error.value
  }
  await giveBack()
}

const remove = useAdminAction()
const removing = ref(false)
const toRemove = shallowRef<AdminAnnouncement | null>(null)
const removeError = ref<string | null>(null)
function askToRemove(item: AdminAnnouncement): void {
  toRemove.value = item
  removeError.value = null
  removing.value = true
}
async function removeIt(): Promise<void> {
  const item = toRemove.value
  if (!item) return
  removeError.value = null
  const giveBack = rowPlace('data-announcement-id', item.id, 'main')
  let isLost = false
  const { ok } = await remove.run(async () => {
    try {
      await api.delete(`/announcements/${item.id}`)
    } catch (cause) {
      // Gone already: as it should be.
      if (isApiError(cause) && cause.status === 404) return
      isLost = isAnswerLost(cause)
      throw cause
    }
  }, t('announcements.admin.about.delete'))
  if (isLost) await list.reload()
  if (!ok && !(isLost && !list.error.value && !list.hasMore.value && !found(item.id))) {
    removeError.value = isLost ? t('announcements.admin.delete_lost') : remove.error.value
    return
  }
  without(item.id)
  removing.value = false
  if (editing.value?.id === item.id) {
    if (changed.value.length) adoptNothing()
    else open(null)
  }
  toasts.success(t('announcements.admin.done.deleted'))
  await giveBack()
}

const busy = computed(() => save.pending.value || end.pending.value || remove.pending.value)

// --- choices and the preview --------------------------------------------------------------------------------------------
const audiences = computed(() => (['all', 'personal', 'freelance', 'company'] as const).map((value) => ({ value, label: t(`announcements.admin.audience.${value}`) })))
const pages = computed(() => {
  const known = ANNOUNCEMENT_PAGES.flatMap(({ path }) => {
    const label = pageName(path)
    return label ? [{ value: path, label }] : []
  })
  // One that was stored by other means stays as it is.
  const stored = editing.value?.opens
  const other = stored && !known.some((page) => page.value === stored) ? [{ value: stored, label: `\u2066${stored}\u2069` }] : []
  return [{ value: '', label: t('announcements.admin.opens_nothing') }, ...known, ...other]
})
const preview = computed(() => oneLine(locale.value === 'ar' ? draft.text_ar : draft.text_en))
const zone = computed(() => new Intl.DateTimeFormat().resolvedOptions().timeZone.replaceAll('_', ' '))
const isPublished = computed(() => editing.value?.is_published ?? false)
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('admin.nav.announcements')" :caption="t('announcements.admin.text')" />
    <div class="grid items-start gap-[22px] xl:grid-cols-[3fr_2fr]">
      <UiCard :title="t(editing ? 'announcements.admin.change_title' : 'announcements.admin.new')" :description="isPublished ? t('announcements.admin.change_text') : undefined" class="min-w-0 scroll-mt-4">
        <!-- Nothing is sent by the Enter key: publishing is for a button that says so. -->
        <form ref="form" class="flex flex-col gap-4" novalidate data-testid="announcement-form" @submit.prevent>
          <div class="grid gap-4 md:grid-cols-2">
            <UiField v-for="language in ['ar', 'en'] as const" :key="language" v-slot="{ id, describedBy, invalid }" :label="t(`announcements.admin.in_${language}`)" :error="errorOf(`text_${language}`)">
              <textarea
                :id="id"
                v-model="draft[`text_${language}`]"
                :name="`text_${language}`"
                rows="2"
                maxlength="200"
                :lang="language"
                :dir="language === 'ar' ? 'rtl' : 'ltr'"
                :aria-describedby="describedBy"
                :aria-invalid="invalid || undefined"
                class="w-full rounded-field border bg-ground px-4 py-2.5 text-body text-ink"
                :class="invalid ? 'border-danger' : 'border-muted/70'"
                @keydown.enter.prevent
              />
            </UiField>
            <UiSelect v-model="draft.audience" :label="t('announcements.admin.audience_label')" name="audience" :options="audiences" :error="errorOf('audience')" />
            <UiSelect v-model="draft.opens" :label="t('announcements.admin.opens')" name="opens" :options="pages" :error="errorOf('opens')" />
            <AnnouncementMoment v-model="draft.starts_at" :label="t('announcements.admin.starts')" name="starts_at" :hint="t('announcements.admin.starts_hint')" :error="errorOf('starts_at')" />
            <AnnouncementMoment v-model="draft.ends_at" :label="t('announcements.admin.ends')" name="ends_at" :hint="t('announcements.admin.ends_hint')" :error="errorOf('ends_at')" />
          </div>
          <p class="text-caption text-muted" data-testid="zone">
            <i18n-t keypath="announcements.admin.zone" scope="global"><template #zone><span class="ltr-run">{{ zone }}</span></template></i18n-t>
          </p>
          <UiNotice v-if="failure" :kind="orphaned ? 'attention' : 'danger'" class="bg-ground!" data-testid="form-error">{{ failure }}</UiNotice>
          <div class="flex flex-wrap items-center gap-3.5">
            <UiButton :loading="sending === 'publish'" :disabled="busy" data-testid="publish" @click="submit(true)">{{ isPublished ? t('common.save') : t('announcements.admin.publish') }}</UiButton>
            <UiButton variant="secondary" :loading="sending === 'draft'" :disabled="busy" data-testid="save-draft" @click="submit(false)">{{ t(isPublished ? 'announcements.admin.to_draft' : 'announcements.admin.save_draft') }}</UiButton>
            <UiButton v-if="editing" variant="link" :disabled="busy" data-testid="stop" @click="stop">{{ t('common.cancel') }}</UiButton>
          </div>
        </form>
      </UiCard>

      <div class="flex min-w-0 flex-col gap-[22px]">
        <section class="flex flex-col gap-3.5" aria-labelledby="announcement-preview" data-testid="preview">
          <h2 id="announcement-preview" class="text-section text-ink">{{ t('announcements.admin.preview') }}</h2>
          <AnnouncementLine :text="preview || t('announcements.admin.preview_empty')" :to="draft.opens ? localePath('/app') : null" closable preview />
          <p class="text-caption text-muted">{{ t('announcements.admin.preview_text') }}</p>
        </section>

        <UiCard :title="t('announcements.admin.before')">
          <UiNotice v-if="endFailure" kind="danger" class="mb-3 bg-ground!" data-testid="list-error">{{ endFailure }}</UiNotice>
          <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" :empty-message="t('announcements.admin.empty')" @retry="list.reload()">
            <UiList data-testid="announcements">
              <AdminAnnouncementRow v-for="item in list.items.value" :key="item.id" :item="item" :busy="busy" :ending="ending === item.id" @change="change(item)" @end="endNow(item)" @remove="askToRemove(item)" />
            </UiList>
            <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
          </UiAsync>
        </UiCard>
      </div>
    </div>

    <UiConfirmDialog v-model:open="removing" :title="t('announcements.admin.delete_title')" :message="t('announcements.admin.delete_text')" :confirm-label="t('announcements.admin.delete')" danger :pending="remove.pending.value" :error="removeError" @confirm="removeIt">
      <p class="text-body font-semibold break-words text-ink"><bdi>{{ toRemove ? announcementText(toRemove, locale) : '' }}</bdi></p>
    </UiConfirmDialog>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
