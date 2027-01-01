<script setup lang="ts">
import type { AssistantAction } from '../types/assistant'

// Something Claude prepared, to approve with one tap. The words and amounts are the API's: what it answered when the
// change was tried. Once decided, one line stays.
const props = defineProps<{ action: AssistantAction; pending?: boolean; disabled?: boolean; note?: string }>()
const emit = defineEmits<{ confirm: []; dismiss: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const headingId = useId()
const card = computed(() => props.action.card)
const labels = useLabels()
// A card about features has no name of its own, since the API does not know what a client calls them.
const name = computed(() => {
  const features = card.value.rows.flatMap((row) => (row.type === 'feature' && typeof row.value === 'string' ? [labels.moduleName(row.value)] : []))
  return card.value.summary ?? (labels.list(features) || card.value.title)
})
const place = computed(() => placeOf(card.value))
// The API may name an icon this app does not have yet.
const icon = computed(() => (resolveIcon(card.value.icon) ? card.value.icon : 'message-circle'))
const result = computed(() => {
  if (props.action.status === 'done') return { icon: 'circle-check', tone: 'text-positive', text: card.value.done }
  if (props.action.status === 'dismissed') return { icon: 'x', tone: 'text-muted', text: t(card.value.is_danger ? 'assistant.card.kept' : 'assistant.card.dismissed') }
  return { icon: 'circle-alert', tone: 'text-danger', text: t('assistant.card.failed') }
})
</script>

<template>
  <div v-if="action.status !== 'proposed'" class="w-full max-w-[420px] rounded-card bg-surface px-[18px] py-1.5" :data-testid="`card-${action.status}`" :data-action="action.id">
    <div class="flex min-h-11 items-center gap-2.5">
      <UiIcon :name="result.icon" :size="20" class="shrink-0" :class="result.tone" />
      <p class="min-w-0 flex-1 text-body break-words"><span class="font-semibold" :class="result.tone">{{ result.text }}</span> · <bdi>{{ name }}</bdi></p>
      <UiMoney v-if="card.amount" :amount="card.amount.amount" :currency="card.amount.currency" class="shrink-0 text-amount" />
      <NuxtLink v-if="action.status === 'done' && place" :to="localePath(place)" class="inline-flex min-h-11 shrink-0 items-center text-button text-primary hover:text-primary-strong" :aria-label="t('assistant.card.open_named', { name })" data-testid="card-open">{{ t('assistant.card.open') }}</NuxtLink>
    </div>
    <p v-if="action.error" class="pb-2 text-caption text-muted">{{ action.error }}</p>
  </div>

  <section v-else class="flex w-full max-w-[420px] flex-col gap-2.5 rounded-card bg-surface px-[18px] py-4" :aria-labelledby="headingId" data-testid="card" :data-action="action.id">
    <header class="flex flex-wrap items-center gap-3">
      <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full" :class="card.is_danger ? 'bg-ground text-danger' : 'bg-primary-soft text-primary-strong'"><UiIcon :name="icon" :size="20" /></span>
      <h2 :id="headingId" class="min-w-0 flex-1 text-row font-bold break-words">{{ card.title }}</h2>
      <UiMoney v-if="card.amount" :amount="card.amount.amount" :currency="card.amount.currency" :plus="card.sign === 1" class="text-stat" data-testid="card-amount" />
    </header>
    <dl>
      <div v-for="(row, index) in card.rows" :key="index" class="flex min-h-[42px] items-center gap-3 border-b border-line py-1.5 last:border-0">
        <dt class="shrink-0 text-caption text-muted">{{ row.label }}</dt>
        <dd class="min-w-0 flex-1 text-end text-body font-semibold break-words">
          <template v-if="row.was !== null">
            <span class="sr-only">{{ t('assistant.card.before') }}</span>
            <s class="font-normal text-muted"><AssistantValue :type="row.type" :value="row.was" /></s>{{ ' ' }}
            <span class="sr-only">{{ t('assistant.card.after') }}</span>
          </template>
          <AssistantValue v-if="row.value !== null" :type="row.type" :value="row.value" />
          <template v-else>{{ t('assistant.card.nothing') }}</template>
        </dd>
      </div>
    </dl>
    <p v-if="card.note" class="text-caption text-muted">{{ card.note }}</p>
    <UiNotice v-if="note" kind="attention" data-testid="card-note">{{ note }}</UiNotice>
    <div class="flex gap-2">
      <UiButton class="flex-1" :variant="card.is_danger ? 'danger' : 'primary'" :icon="card.is_danger ? undefined : 'check'" :loading="pending" :disabled="disabled" data-testid="card-confirm" @click="emit('confirm')">{{ card.button }}</UiButton>
      <UiButton variant="secondary" :disabled="disabled || pending" data-testid="card-dismiss" @click="emit('dismiss')">{{ t(card.is_danger ? 'assistant.card.keep' : 'common.cancel') }}</UiButton>
    </div>
  </section>
</template>
