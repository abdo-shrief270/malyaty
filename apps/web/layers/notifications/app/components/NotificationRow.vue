<script setup lang="ts">
import { NuxtLink } from '#components'
import type { AppNotification } from '../types/notifications'

// One notification. The whole row opens what it is about; without that, a tap only marks it as read.
//
//   when   the time or the day it came
//
// The texts go the way of their own first letter, without the names the API marks in them. A <bdi> would count those, too, and turn
// "الإيجار is due today" around.
const props = defineProps<{ notification: AppNotification; when: string }>()
defineEmits<{ read: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()

const path = computed(() => targetPath(props.notification.target))
const unread = computed(() => isUnread(props.notification))
const icon = computed(() => resolveIcon(props.notification.icon) ?? resolveIcon('bell'))
/** What the title is: a link, a button, or only text. */
const control = computed(() => {
  if (path.value) return { is: NuxtLink, to: localePath(path.value) }
  return unread.value ? { is: 'button', type: 'button' } : null
})
</script>

<template>
  <UiListRow class="relative flex-nowrap!" :data-notification-id="notification.id" :data-unread="unread">
    <template #start>
      <span class="inline-flex size-10 items-center justify-center rounded-full" :class="notification.tone === 'attention' ? 'bg-ground text-attention' : 'bg-primary-soft text-primary-strong'"><UiIcon :icon="icon" :size="20" /></span>
    </template>
    <template #title>
      <component
        :is="control.is"
        v-if="control"
        :to="control.to"
        :type="control.type"
        class="text-start after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"
        :class="{ 'font-bold': unread }"
        data-testid="notification-open"
        @click="$emit('read')"
      >
        <span v-if="unread" class="sr-only">{{ t('notifications.unread') }} </span><span class="[unicode-bidi:plaintext]">{{ notification.title }}</span>
      </component>
      <span v-else class="[unicode-bidi:plaintext]" :class="{ 'text-muted': !notification.is_available }">{{ notification.title }}</span>
    </template>
    <template v-if="notification.body" #caption><span class="[unicode-bidi:plaintext]">{{ notification.body }}</span></template>
    <template #end>
      <span class="flex items-center gap-3">
        <span class="flex flex-col items-end">
          <UiMoney v-if="notification.amount" v-bind="notification.amount" :plus="notification.tone === 'positive'" class="text-amount" />
          <time class="text-caption text-muted" :datetime="notification.created_at">{{ when }}</time>
        </span>
        <!-- With the bold title, so that not only the colour says it. -->
        <span class="size-2.5 rounded-full" :class="{ 'bg-primary': unread }" aria-hidden="true" />
      </span>
    </template>
  </UiListRow>
</template>
