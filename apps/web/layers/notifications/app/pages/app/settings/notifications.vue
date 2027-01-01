<script setup lang="ts">
import type { DaysBefore } from '../../../types/notifications'

// What somebody is told about beside the app, when, and on which devices. A change is saved at once. The choices are for the open
// workspace; the devices are the user's own, and are here without a workspace too.
const { t } = useI18n()
const localePath = useLocalePath()
const { current, list } = useWorkspaces()
const { shown, pending, error, reload, change } = useNotificationPreferences()
const { config } = usePush()

useHead({ title: () => t('notifications.title') })

/** Push cannot be had anywhere: nothing is said about it. Until that is known the column is there. */
const hasPush = computed(() => !config.value || !!config.value.web || !!config.value.fcm)

const days = [1, 2, 3, 7] as const
const dayChoices = computed(() => days.map((value) => ({ value: String(value), label: t(`notifications.preferences.days.${value}`) })))
const hours = computed(() => {
  const say = (time: string): string => {
    const { time: clock, part } = hourOfDay(time)
    return t(`notifications.preferences.clock.${part}`, { time: clock })
  }
  return shown.value && t('notifications.preferences.hours', { from: say(shown.value.hours.from), to: say(shown.value.hours.to) })
})
</script>

<template>
  <div class="flex flex-col gap-[22px]">
    <h2 class="sr-only">{{ t('notifications.title') }}</h2>
    <div class="grid items-start gap-[22px] xl:grid-cols-[minmax(0,6fr)_minmax(0,4fr)]">
      <template v-if="current">
        <UiAsync :pending="pending && !shown" :error="shown ? null : error" skeleton="form" @retry="reload()">
          <template v-if="shown">
            <UiCard :title="t('notifications.preferences.what')" data-testid="preferences">
              <p class="-mt-3 mb-3 text-caption text-muted">
                {{ t('notifications.preferences.in_app') }}
                <template v-if="list.length > 1">{{ t('notifications.preferences.for_workspace', { name: isolate(current.name) }) }}</template>
              </p>
              <PreferenceGroups v-if="shown.groups.length" :groups="shown.groups" :push="hasPush" @change="change" />
              <UiNotice v-if="!shown.email.is_verified" kind="attention" class="mt-3 bg-ground!" data-testid="email-unverified">
                {{ t('notifications.preferences.unverified') }}
                <template #action>
                  <UiButton variant="secondary" size="sm" :to="localePath('/auth/verify-email')">{{ t('notifications.preferences.verify') }}</UiButton>
                </template>
              </UiNotice>
            </UiCard>
          </template>
        </UiAsync>
      </template>
      <div class="flex flex-col gap-[22px]">
        <template v-if="current && shown">
          <UiCard :title="t('notifications.preferences.when')">
            <UiSelect
              :model-value="String(shown.days_before)"
              name="days_before"
              :label="t('notifications.preferences.remind_me')"
              :options="dayChoices"
              :hint="hours ?? undefined"
              @update:model-value="(value) => change({ days_before: Number(value) as DaysBefore })"
            />
          </UiCard>
          <UiCard :title="t('notifications.preferences.digests.title')">
            <ul class="flex flex-col gap-2">
              <li v-for="digest in (['weekly', 'monthly'] as const)" :key="digest" class="flex items-center justify-between gap-4">
                <div class="min-w-0">
                  <p class="text-body font-medium text-ink">{{ t(`notifications.preferences.digests.${digest}`) }}</p>
                  <p v-if="digest === 'weekly'" class="text-caption text-muted">{{ t('notifications.preferences.digests.text') }}</p>
                </div>
                <UiSwitch hide-label :label="t(`notifications.preferences.digests.${digest}`)" :model-value="shown.digests[digest]" :data-testid="`digest-${digest}`" @toggle="(value: boolean) => change({ digests: { [digest]: value } })" />
              </li>
            </ul>
          </UiCard>
        </template>
        <PushDevices />
      </div>
    </div>
  </div>
</template>
