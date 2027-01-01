<script setup lang="ts">
import type { FeedbackItem } from '../../../types/feedback'

// Settings, Tell us: writing to us, the ideas of others, and what became of one's own. The email with our answer leads here.
// Support that acts as somebody writes and votes nothing in their name; the API refuses it as well.
const { t } = useI18n()
const impersonation = useImpersonation()
const isSupport = computed(() => impersonation.state.value.active)

useHead({ title: () => t('feedback.title') })

const mine = useTemplateRef<{ reload: () => Promise<void>; add: (item: FeedbackItem) => void }>('mine')
const ideas = useTemplateRef<{ reload: () => Promise<void> }>('ideas')
</script>

<template>
  <div class="flex max-w-2xl flex-col gap-5">
    <UiNotice v-if="isSupport" :title="t('feedback.title')" data-testid="feedback-support">{{ t('feedback.support') }}</UiNotice>
    <FeedbackForm v-else @sent="(item) => mine?.add(item)" @lost="mine?.reload()" />
    <FeedbackIdeas ref="ideas" :readonly="isSupport" />
    <FeedbackMine ref="mine" :readonly="isSupport" @deleted="ideas?.reload()" />
  </div>
</template>
