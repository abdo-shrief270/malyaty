<script setup lang="ts">
import type { PreferenceGroup, PreferencesChange } from '../types/notifications'

// What somebody is told about, and where beside the app: a tick for the device and one for the email in each row.
//
//   push   whether push can be had at all; without it there is no column for it
defineProps<{ groups: PreferenceGroup[]; push: boolean }>()
const emit = defineEmits<{ change: [change: PreferencesChange] }>()

const { t } = useI18n()
const id = useId()

function set(group: PreferenceGroup, channel: 'push' | 'email', event: Event): void {
  const box = event.target as HTMLInputElement
  emit('change', { groups: [{ key: group.key, [channel]: box.checked }] })
}
</script>

<template>
  <table class="w-full border-collapse" data-testid="preference-groups">
    <caption class="sr-only">{{ t('notifications.preferences.what') }}</caption>
    <thead>
      <tr class="text-caption text-muted">
        <th scope="col" class="p-0 font-normal"><span class="sr-only">{{ t('notifications.preferences.about') }}</span></th>
        <th v-if="push" :id="`${id}-push`" scope="col" class="w-14 p-0 text-center font-normal sm:w-16">{{ t('notifications.preferences.push') }}</th>
        <th :id="`${id}-email`" scope="col" class="w-14 p-0 text-center font-normal sm:w-16">{{ t('notifications.preferences.email') }}</th>
      </tr>
    </thead>
    <tbody class="divide-y divide-line">
      <tr v-for="group in groups" :key="group.key" :data-group="group.key">
        <th :id="`${id}-${group.key}`" scope="row" class="py-2.5 pe-2 text-start font-normal">
          <span class="block text-row break-words text-ink">{{ group.name }}</span>
          <span class="block text-caption break-words text-muted">{{ group.description }}</span>
        </th>
        <td v-for="channel in (push ? (['push', 'email'] as const) : (['email'] as const))" :key="channel" class="p-0 text-center align-middle">
          <label class="inline-flex size-11 cursor-pointer items-center justify-center">
            <!-- The page owns the value: a change that is refused goes back. -->
            <input type="checkbox" :checked="group[channel]" :name="`${group.key}.${channel}`" :aria-labelledby="`${id}-${group.key} ${id}-${channel}`" class="size-6 cursor-pointer accent-primary" @change="set(group, channel, $event)">
          </label>
        </td>
      </tr>
    </tbody>
  </table>
</template>
