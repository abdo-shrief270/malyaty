<script setup lang="ts">
import type { ApiData, Device } from '~/types/api'

// Browser sessions and mobile devices that are signed in (GET /me/devices), each with "Sign out"
// (DELETE /me/devices/{id}). This browser is marked; it signs out with the ordinary sign-out.
const { t, locale } = useI18n()
const api = useApi()
const toasts = useToasts()

useHead({ title: () => t('settings.sections.devices') })

const devices = useLoad(async () => (await api.get<ApiData<Device[]>>('/me/devices')).data)

const target = ref<Device | null>(null)
const open = ref(false)
const form = useFormSubmit()

function ask(device: Device): void {
  target.value = device
  form.clear()
  open.value = true
}

async function revoke(): Promise<void> {
  const device = target.value
  if (!device) return
  const { ok } = await form.run(() => api.delete(`/me/devices/${device.id}`))
  if (!ok) return
  open.value = false
  toasts.success(t('devices.revoked'))
  await devices.reload()
}
</script>

<template>
  <UiCard :title="t('settings.sections.devices')" :description="t('devices.text')">
    <UiAsync :pending="devices.pending.value" :error="devices.error.value" :empty="!devices.data.value?.length" :empty-message="t('devices.empty')" @retry="devices.reload()">
      <UiList data-testid="devices">
        <UiListRow v-for="device in devices.data.value ?? []" :key="device.id" :title="device.name" :data-device-id="device.id">
          <template #start>
            <span class="inline-flex size-10 items-center justify-center rounded-nav bg-primary-soft text-primary-strong"><UiIcon name="devices" :size="22" /></span>
          </template>
          <template #caption>
            {{ t(`devices.platforms.${device.platform}`) }} · {{ t('devices.last_seen', { when: formatDateTime(device.last_seen_at, locale) }) }}
          </template>
          <template #end>
            <UiStatus v-if="device.current" kind="positive">{{ t('devices.current') }}</UiStatus>
            <UiButton v-else variant="secondary" size="sm" :data-testid="`revoke-${device.id}`" @click="ask(device)">{{ t('devices.revoke') }}</UiButton>
          </template>
        </UiListRow>
      </UiList>
    </UiAsync>

    <UiConfirmDialog
      v-model:open="open"
      :title="t('devices.revoke_title')"
      :message="t('devices.revoke_text', { name: target?.name ?? '' })"
      :confirm-label="t('devices.revoke')"
      danger
      :pending="form.pending.value"
      :error="form.error.value"
      @confirm="revoke"
    />
  </UiCard>
</template>
