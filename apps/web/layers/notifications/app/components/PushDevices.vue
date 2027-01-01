<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { PushDevice } from '../types/notifications'

// Where the user gets push, with a try and a way to end it, and first how it stands with this device. It belongs to the user, so
// it needs no workspace. Where push is not set up on the server there is nothing here at all.
const { t, locale } = useI18n()
const api = useApi()
const toasts = useToasts()
const describe = useApiErrorMessage()
const { phone, install } = useInstall()
const { status, pending, howToAllow, turnOn, turnOff, removeAtApi } = usePushHere()

const root = ref<HTMLElement | null>(null)
const devices = useLoad(async () => (await api.get<ApiData<PushDevice[]>>('/push-devices')).data)
/** This device, while it gets nothing. */
const offer = computed(() => (['off', 'install', 'blocked', 'unsupported'].includes(status.value) ? status.value : null))
/** This one first. What the API still has for it does not count while the browser has nothing: one row says how it stands. */
const list = computed(() => (devices.data.value ?? []).filter((device) => !device.is_current || !offer.value).sort((a, b) => Number(b.is_current) - Number(a.is_current)))
const isShown = computed(() => list.value.length > 0 || !['unknown', 'none'].includes(status.value))
const offerText = computed(() => (offer.value === 'blocked' ? howToAllow.value : t(`notifications.push.${offer.value === 'off' ? 'no_amounts' : offer.value}`)))

const here = computed(() => t(phone ? 'notifications.devices.this_phone' : 'notifications.devices.this_computer'))
const nameOf = (device: PushDevice): string => (device.is_current ? here.value : device.name)
const factOf = (device: PushDevice): string => (device.is_current ? device.name : t('notifications.devices.since', { date: formatDate(device.created_at, locale.value) }))

// The keyboard stays in the card when the button that was used goes away with its row.
async function giveFocusBack(): Promise<void> {
  await nextTick()
  if (isFocusLost()) root.value?.focus({ preventScroll: true })
}

async function start(): Promise<void> {
  if (await turnOn()) await devices.reload()
  await giveFocusBack()
}

const busy = ref<string | null>(null)
async function act(device: PushDevice, action: () => Promise<unknown>, done: string): Promise<void> {
  if (busy.value) return
  busy.value = device.id
  try {
    await action()
    toasts.success(done)
  } catch (cause) {
    const isTooMany = isApiError(cause) && cause.status === 429
    // That support may not do it is said by the shell.
    if (!isApiError(cause) || cause.code !== 'impersonation_forbidden') toasts.error(isTooMany ? t('notifications.devices.too_many') : describe(cause))
    if (isAnswerLost(cause) || (isApiError(cause) && cause.status === 404)) await devices.reload()
  } finally {
    busy.value = null
  }
}
const send = (device: PushDevice) => act(device, () => api.post(`/push-devices/${device.id}/test`), t('notifications.devices.sent'))
async function remove(device: PushDevice): Promise<void> {
  await act(
    device,
    async () => {
      await (device.is_current ? turnOff(device.id) : removeAtApi(device.id))
      devices.data.value = (devices.data.value ?? []).filter(({ id }) => id !== device.id)
    },
    t('notifications.devices.removed'),
  )
  await giveFocusBack()
}
</script>

<template>
  <div v-if="isShown" ref="root" tabindex="-1" class="outline-none">
    <UiCard :title="t('notifications.devices.title')" data-testid="push-devices">
      <UiAsync :pending="devices.pending.value && !devices.data.value" :error="devices.data.value ? null : devices.error.value" :skeleton-count="1" @retry="devices.reload()">
        <UiList>
          <UiListRow v-if="offer" :title="here" data-testid="this-device">
            <template #caption><span role="status">{{ offerText }}</span></template>
            <template v-if="offer === 'off' || offer === 'install'" #end>
              <UiButton v-if="offer === 'off'" size="sm" :loading="pending" data-testid="push-on" @click="start">{{ t('notifications.push.turn_on') }}</UiButton>
              <UiButton v-else size="sm" data-testid="push-install" @click="install">{{ t('install.action') }}</UiButton>
            </template>
          </UiListRow>
          <UiListRow v-for="device in list" :key="device.id" :title="nameOf(device)" :data-push-device="device.id">
            <template #caption>
              {{ factOf(device) }}
              <span v-if="device.is_current && !device.is_lasting" class="block" data-testid="push-not-lasting">{{ t('notifications.push.not_lasting') }}</span>
            </template>
            <template #end>
              <UiButton variant="link" size="sm" :disabled="busy !== null" :aria-label="t('notifications.devices.of', { action: t('notifications.devices.send'), name: nameOf(device) })" data-testid="push-test" @click="send(device)">{{ t('notifications.devices.send') }}</UiButton>
              <UiIconButton icon="trash" :label="t('notifications.devices.of', { action: t('notifications.devices.remove'), name: nameOf(device) })" :disabled="busy !== null" data-testid="push-remove" @click="remove(device)" />
            </template>
          </UiListRow>
        </UiList>
      </UiAsync>
    </UiCard>
  </div>
</template>
