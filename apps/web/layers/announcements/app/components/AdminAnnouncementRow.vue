<script setup lang="ts">
import type { AdminAnnouncement } from '../types/announcements'

// One announcement in the panel's list, with what can be done with it.
const props = defineProps<{ item: AdminAnnouncement; busy: boolean; ending: boolean }>()
defineEmits<{ change: []; end: []; remove: [] }>()

const { t, locale } = useI18n()
const labels = useAdminLabels()

const text = computed(() => announcementText(props.item, locale.value))
/** When it shows. One that was published without a beginning began then. */
const time = computed(() => {
  const { state, starts_at: from, ends_at: until, published_at: published } = props.item
  const start = from && published && state !== 'planned' && from < published ? published : (from ?? published)
  if (state === 'showing') return until ? t('announcements.admin.until', { until: labels.recent(until) }) : t('announcements.admin.open_end')
  if (start && until) return t('announcements.admin.from_until', { from: labels.recent(start), until: labels.recent(until) })
  if (start) return t('announcements.admin.from', { from: labels.recent(start) })
  return until ? t('announcements.admin.until', { until: labels.recent(until) }) : null
})
</script>

<template>
  <li class="flex flex-col gap-1 py-3" :data-announcement-id="item.id">
    <div class="flex items-start gap-3.5">
      <div class="min-w-0 flex-1">
        <p class="text-row break-words text-ink" dir="auto">{{ text }}</p>
        <p class="text-caption text-muted">{{ t(`announcements.admin.audience.${item.audience}`) }}<template v-if="time"> · {{ time }}</template></p>
      </div>
      <div class="flex shrink-0 flex-col items-end text-caption text-muted">
        <UiStatus :kind="item.state === 'showing' ? 'positive' : 'neutral'" data-testid="state">{{ t(`announcements.admin.state.${item.state}`) }}</UiStatus>
        <template v-if="item.state === 'showing' || item.state === 'ended' || item.seen">
          <span data-testid="seen">{{ t('announcements.admin.seen', { count: labels.count(item.seen) }) }}</span>
          <span data-testid="closed">{{ t('announcements.admin.closed', { count: labels.count(item.closed) }) }}</span>
        </template>
      </div>
    </div>
    <div class="-ms-1 flex flex-wrap gap-x-4">
      <UiButton variant="link" :disabled="busy" data-testid="change" @click="$emit('change')">{{ t('announcements.admin.change') }}<span class="sr-only">: {{ text }}</span></UiButton>
      <UiButton v-if="item.state === 'showing'" variant="link" :disabled="busy" :loading="ending" data-testid="end" @click="$emit('end')">{{ t('announcements.admin.end') }}<span class="sr-only">: {{ text }}</span></UiButton>
      <UiButton variant="link" :disabled="busy" data-testid="remove" @click="$emit('remove')">{{ t('announcements.admin.delete') }}<span class="sr-only">: {{ text }}</span></UiButton>
    </div>
  </li>
</template>
