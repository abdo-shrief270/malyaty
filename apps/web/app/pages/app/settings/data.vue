<script setup lang="ts">
import type { AccountDeletion, ApiData, DataExport } from '~/types/api'

// A copy of the user's data, and deleting the account (packages/contracts/openapi/account_data.yaml).
//   - the copy is prepared in the background: while it is, the page asks now and then whether it is ready
//   - all of it needs a fresh code from a user with two-factor authentication (`403 two_factor_required`, answered
//     through POST /auth/2fa/challenge)
//   - deleting needs the password, and is refused while other people work in a workspace of the user
const ASK_EVERY = 5000

const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useApi()
const session = useSession()
const labels = useLabels()

useHead({ title: () => t('settings.sections.data') })

// --- the copy ---------------------------------------------------------------------------------------------------
const copy = useLoad(async () => (await api.get<ApiData<DataExport | null>>('/me/data-export')).data)
const copyForm = useFormSubmit()
const isReady = computed(() => copy.data.value?.status === 'ready')
const isPreparing = computed(() => copy.data.value?.status === 'queued')

let timer: ReturnType<typeof setTimeout> | undefined
watch(copy.data, (data) => {
  clearTimeout(timer)
  if (data?.status === 'queued') timer = setTimeout(askAgain, ASK_EVERY)
})
onBeforeUnmount(() => clearTimeout(timer))

/** Without the skeleton, and a failure is no news: the next time tells. */
async function askAgain(): Promise<void> {
  const before = copy.data.value
  let next = before
  try {
    next = (await api.get<ApiData<DataExport | null>>('/me/data-export')).data
  } catch {
    // The same again, below.
  }
  // Something else was loaded meanwhile, or the page is gone.
  if (copy.data.value === before) copy.data.value = next && { ...next }
}

const prepare = () => withCode(copyForm, async () => {
  copy.data.value = (await api.post<ApiData<DataExport>>('/me/data-export')).data
})

const download = () => withCode(copyForm, async () => {
  startDownload((await api.post<ApiData<{ url: string }>>('/me/data-export/link')).data.url)
})

// --- the second factor, for the two buttons of the copy ----------------------------------------------------------
const codeOpen = ref(false)
const codeForm = useFormSubmit()
const code = ref('')
let waiting: (() => Promise<unknown>) | null = null

async function withCode(form: ReturnType<typeof useFormSubmit>, action: () => Promise<void>): Promise<void> {
  const { ok } = await form.run(action)
  if (ok || form.errorCode.value !== 'two_factor_required') return
  form.clear()
  codeForm.clear()
  code.value = ''
  waiting = () => form.run(action)
  codeOpen.value = true
}

async function sendCode(): Promise<void> {
  const { ok } = await codeForm.run(() => api.post('/auth/2fa/challenge', twoFactorAnswer(code.value)))
  if (!ok) return
  codeOpen.value = false
  await waiting?.()
}

// --- deleting the account ---------------------------------------------------------------------------------------
const deletion = useLoad(async () => (await api.get<ApiData<AccountDeletion>>('/me/deletion')).data)
const names = (list: { name: string }[]): string => labels.list(list.map((workspace) => workspace.name))
const inTheWay = computed(() => (deletion.data.value?.owned ?? []).filter((workspace) => workspace.other_members > 0))

const deleteOpen = ref(false)
const deleteForm = useFormSubmit()
const password = ref('')
const deleteNeedsCode = ref(false)
const deleteCode = ref('')

function askDelete(): void {
  password.value = deleteCode.value = ''
  deleteNeedsCode.value = false
  deleteForm.clear()
  deleteOpen.value = true
}

async function remove(): Promise<void> {
  const { ok } = await deleteForm.run(async () => {
    if (deleteNeedsCode.value) await api.post('/auth/2fa/challenge', twoFactorAnswer(deleteCode.value))
    await api.delete('/me', { body: { password: password.value } })
  })
  if (ok) {
    session.clear()
    hardNavigate(localePath({ path: '/auth/sign-in', query: { session: 'deleted' } }))
    return
  }
  if (deleteForm.errorCode.value === 'two_factor_required') {
    deleteNeedsCode.value = true
    deleteForm.error.value = t('workspace.delete.needs_code')
  } else if (deleteForm.fieldError('password')) {
    // Said at the field.
    deleteForm.error.value = null
  } else if (deleteForm.errorCode.value === 'workspaces_have_members') {
    // Somebody joined since the page was opened: it says who is in the way.
    deleteOpen.value = false
    await deletion.reload()
  }
}
</script>

<template>
  <div class="flex flex-col gap-[22px]">
    <UiCard :title="t('my_data.copy.title')" :description="t('my_data.copy.text')" data-testid="copy-card">
      <UiAsync :pending="copy.pending.value" :error="copy.error.value" skeleton="text" :skeleton-count="2" @retry="copy.reload()">
        <div class="flex max-w-xl flex-col items-start gap-4">
          <UiNotice v-if="copyForm.error.value" kind="danger" data-testid="copy-error">{{ copyForm.error.value }}</UiNotice>
          <UiNotice v-else-if="copy.data.value?.status === 'failed'" kind="danger" data-testid="copy-failed">{{ t('my_data.copy.failed') }}</UiNotice>
          <p v-else-if="isPreparing" class="text-body text-ink" role="status" data-testid="copy-preparing">{{ t('my_data.copy.preparing') }}</p>
          <p v-else-if="isReady" class="text-body text-ink" role="status" data-testid="copy-ready">
            {{ t('my_data.copy.ready', { size: formatBytes(copy.data.value?.size ?? 0, locale), until: formatDateTime(copy.data.value?.expires_at, locale) }) }}
          </p>
          <p v-else-if="copy.data.value?.status === 'expired'" class="text-body text-muted" data-testid="copy-expired">{{ t('my_data.copy.expired') }}</p>
          <div v-if="!isPreparing" class="flex flex-wrap gap-3">
            <UiButton v-if="isReady" :loading="copyForm.pending.value" data-testid="download-copy" @click="download">{{ t('my_data.copy.download') }}</UiButton>
            <UiButton :variant="isReady ? 'secondary' : 'primary'" :loading="!isReady && copyForm.pending.value" :disabled="copyForm.pending.value" data-testid="prepare-copy" @click="prepare">
              {{ isReady ? t('my_data.copy.again') : t('my_data.copy.prepare') }}
            </UiButton>
          </div>
        </div>
      </UiAsync>
    </UiCard>

    <UiCard :title="t('my_data.delete.title')" data-testid="delete-card">
      <UiAsync :pending="deletion.pending.value" :error="deletion.error.value" skeleton="text" @retry="deletion.reload()">
        <div v-if="deletion.data.value" class="flex max-w-xl flex-col items-start gap-4">
          <ul class="flex list-disc flex-col gap-1.5 ps-5 text-body text-ink">
            <li>{{ t('my_data.delete.at_once') }}</li>
            <li v-if="deletion.data.value.owned.length" data-testid="closes">{{ t('my_data.delete.closes', { names: names(deletion.data.value.owned) }) }}</li>
            <li v-if="deletion.data.value.joined.length" data-testid="leaves">{{ t('my_data.delete.leaves', { names: names(deletion.data.value.joined) }) }}</li>
            <li>{{ t('my_data.delete.for_good', { days: deletion.data.value.days }) }}</li>
          </ul>
          <UiNotice v-if="inTheWay.length" kind="attention" :title="t('my_data.delete.in_the_way_title')" data-testid="in-the-way">
            {{ t('my_data.delete.in_the_way', { names: names(inTheWay) }) }}
          </UiNotice>
          <UiButton v-else variant="danger" icon="trash" data-testid="delete-account" @click="askDelete">{{ t('my_data.delete.action') }}</UiButton>
        </div>
      </UiAsync>
    </UiCard>

    <UiConfirmDialog
      v-model:open="codeOpen"
      :title="t('my_data.code_title')"
      :message="t('workspace.delete.needs_code')"
      :confirm-label="t('my_data.code_confirm')"
      :pending="codeForm.pending.value"
      :error="codeForm.error.value"
      :confirm-disabled="!code.trim()"
      @confirm="sendCode"
    >
      <UiCodeInput v-model="code" />
    </UiConfirmDialog>

    <UiConfirmDialog
      v-model:open="deleteOpen"
      :title="t('my_data.delete.confirm_title')"
      :message="t('my_data.delete.confirm_text')"
      :confirm-label="t('my_data.delete.action')"
      danger
      :pending="deleteForm.pending.value"
      :error="deleteForm.error.value"
      :confirm-disabled="!password || (deleteNeedsCode && !deleteCode.trim())"
      @confirm="remove"
    >
      <UiInput v-model="password" :label="t('auth.fields.password')" type="password" name="password" autocomplete="current-password" dir="ltr" required :error="deleteForm.fieldError('password')" />
      <UiCodeInput v-if="deleteNeedsCode" v-model="deleteCode" />
    </UiConfirmDialog>
  </div>
</template>
