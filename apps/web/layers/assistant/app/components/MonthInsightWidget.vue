<script setup lang="ts">
import type { InsightPoint } from '../types/assistant'

// The home page's widget `month_insight`: a few sentences of Claude about the member's month, written when they ask. The
// figures beside them are those of our reports. What Claude writes is shown as text.
defineProps<{ widgetKey?: string; size?: string }>()

const { t, locale } = useI18n()
const { current } = useWorkspaces()
const claude = useClaude()
const { insight, isThinking, isAsking, failure, usedUpUntil, isLost, ask, lookAgain } = useInsight()

const written = computed(() => (insight.data.value?.status === 'done' ? insight.data.value : null))
const month = computed(() => insight.data.value?.month ?? '')
const monthName = computed(() => (month.value ? new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long', timeZone: 'UTC' }).format(new Date(`${month.value}-01T00:00:00Z`)) : ''))
const failed = computed(() => {
  const error = insight.data.value?.status === 'failed' ? insight.data.value.error : undefined
  return error === undefined ? null : error === 'paused' ? 'assistant.failed.paused' : error === 'refused' ? 'assistant.insight.refused' : 'assistant.insight.failed'
})
const isOver = computed(() => month.value < todayIn(current.value?.timezone).slice(0, 7))

const looks: Record<InsightPoint['tone'], { icon: string; tone: string; word?: string }> = {
  good: { icon: 'circle-check', tone: 'text-positive', word: 'assistant.insight.good' },
  watch: { icon: 'circle-alert', tone: 'text-attention', word: 'assistant.insight.watch' },
  plain: { icon: 'info', tone: 'text-primary-strong' },
}
const lookOf = (point: InsightPoint) => looks[point.tone] ?? looks.plain

/** They asked, and have not agreed yet that Claude gets their data. */
const isAgreeing = ref(false)
function onAsk(): void {
  if (claude.hasAgreed.value) void ask()
  else isAgreeing.value = true
}
// Not an event of the card that asks: it is gone by then.
watch(claude.hasAgreed, (agreed) => {
  if (!agreed || !isAgreeing.value) return
  isAgreeing.value = false
  void ask()
})
watch(isAsking, (asking) => {
  // Refused for want of the agreement: taken back in another tab, or its words are new.
  if (!asking && !claude.hasAgreed.value) isAgreeing.value = true
})
</script>

<template>
  <ClaudeConsent v-if="isAgreeing && !claude.isPaused.value" :agree-label="t('assistant.agree')" :refuse-label="t('assistant.not_now')" @refused="isAgreeing = false" />
  <UiCard v-else :title="monthName ? t('assistant.insight.title', { month: monthName }) : undefined" data-testid="insight">
    <UiAsync :pending="insight.pending.value" :error="insight.error.value" skeleton="text" @retry="insight.load()">
      <div class="flex flex-col items-start gap-3">
        <p v-if="!claude.isAvailable.value" class="text-body text-muted">{{ t('claude.settings.unavailable') }}</p>
        <div v-else-if="isLost" class="flex flex-col items-start gap-2" data-testid="insight-lost">
          <p role="alert" class="text-body">{{ t('assistant.insight.lost') }}</p>
          <UiButton variant="secondary" @click="lookAgain">{{ t('assistant.look_again') }}</UiButton>
        </div>
        <ClaudeThinking v-else-if="isThinking" :text="t('assistant.insight.thinking', { month: monthName })" />
        <template v-else>
          <template v-if="written">
            <p class="text-body font-semibold break-words" dir="auto" data-testid="insight-headline">{{ written.headline }}</p>
            <ul class="w-full" data-testid="insight-points">
              <li v-for="(point, index) in written.points" :key="index" class="flex items-start gap-3 border-b border-line py-3 first:pt-0 last:border-0 last:pb-0">
                <UiIcon :name="lookOf(point).icon" :size="20" class="mt-0.5 shrink-0" :class="lookOf(point).tone" />
                <div class="min-w-0 flex-1">
                  <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                    <h3 class="min-w-0 text-row break-words">
                      <span v-if="lookOf(point).word" class="sr-only">{{ t(lookOf(point).word!) }}</span>
                      <bdi>{{ point.title }}</bdi>
                    </h3>
                    <UiMoney v-if="point.amount" :amount="point.amount.amount" :currency="point.amount.currency" class="shrink-0 text-amount" />
                  </div>
                  <p class="text-body break-words text-muted" dir="auto">{{ point.text }}</p>
                </div>
              </li>
            </ul>
            <p class="text-caption text-muted">{{ t('assistant.insight.written', { date: formatDate(written.written_at, locale, current?.timezone) }) }}</p>
            <AssistantReport :key="written.written_at ?? ''" :about="{ month }" />
          </template>
          <p v-else-if="failed" role="alert" class="text-body" data-testid="insight-failed">{{ t(failed) }}</p>
          <p v-else-if="!claude.isPaused.value" class="text-body text-muted">{{ t('assistant.insight.text') }}</p>

          <!-- Stopped for everybody: nothing can be asked, and what is written stays. -->
          <div v-if="claude.isPaused.value" role="status" class="text-body" data-testid="insight-paused">
            <p class="font-semibold">{{ t('claude.paused.title') }}</p>
            <p class="text-muted">{{ t('claude.paused.text') }}</p>
          </div>
          <template v-else>
            <p v-if="failure" role="alert" class="text-body text-danger" data-testid="insight-error">{{ failure }}</p>
            <div v-if="usedUpUntil !== null" role="status" class="text-body" data-testid="insight-limit">
              <p class="font-semibold">{{ t('assistant.limit.title') }}</p>
              <p class="text-muted">{{ usedUpUntil ? t('assistant.limit.resets', { date: formatDate(usedUpUntil, locale) }) : t('assistant.limit.text') }}</p>
            </div>
            <UiButton v-else :variant="written ? 'secondary' : 'primary'" class="text-start" :loading="isAsking" data-testid="insight-ask" @click="onAsk">
              {{ written ? t('assistant.insight.again') : t(isOver ? 'assistant.insight.ask_past' : 'assistant.insight.ask_now', { month: monthName }) }}
            </UiButton>
          </template>
        </template>
      </div>
    </UiAsync>
  </UiCard>
</template>
