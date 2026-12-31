<script setup lang="ts">
import { Bug, Lightbulb, MessageCircle } from '@lucide/vue'
import type { AdminFeedback, FeedbackKind } from '../types/feedback'

// One message in the panel's list; all of it leads to the message.
defineProps<{ item: AdminFeedback }>()

const { t } = useI18n()
const localePath = useLocalePath()
const labels = useAdminLabels()
const icons = { bug: Bug, idea: Lightbulb, other: MessageCircle } satisfies Record<FeedbackKind, unknown>
</script>

<template>
  <li class="relative flex min-h-[68px] flex-wrap items-center gap-x-3.5 gap-y-1.5 py-2.5" :data-feedback-id="item.id">
    <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-ground text-primary-strong"><UiIcon :icon="icons[item.kind]" :size="20" /></span>
    <div class="min-w-0 flex-1 basis-48">
      <NuxtLink :to="localePath(`/admin/feedback/${item.id}`)" class="block text-row break-words text-ink after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary" dir="auto">{{ item.title }}</NuxtLink>
      <p class="text-caption break-words text-muted">
        {{ t(`feedback.admin.kinds.${item.kind}`) }} · <bdi v-if="item.user">{{ item.user.name }}</bdi><template v-else>{{ t('feedback.admin.nobody') }}</template> · {{ labels.when(item.created_at) }}
      </p>
    </div>
    <div class="ms-auto flex items-center gap-4">
      <FeedbackVotes v-if="item.kind === 'idea'" :votes="item.votes" />
      <FeedbackStatusText :status="item.status" panel />
    </div>
  </li>
</template>
