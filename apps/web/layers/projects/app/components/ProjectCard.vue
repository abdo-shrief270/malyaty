<script setup lang="ts">
import type { Project } from '../types/projects'

// One project in the list: what came in of what was agreed, what the client still owes, and the hours.
const props = defineProps<{ project: Project }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { roughly, money } = useWorkText()

const isFixed = computed(() => props.project.billing_type === 'fixed')
const price = computed(() => props.project.contract_amount)
const owed = computed(() => {
  const { overdue, open } = props.project.amounts
  if (overdue.amount > 0) return { text: t('projects.late_of', { amount: money(overdue) }), kind: 'text-attention' }
  if (open.amount > 0) return { text: t('projects.waiting_of', { amount: money(open) }), kind: 'text-ink' }
  return { text: t('projects.nothing_waiting'), kind: 'text-muted' }
})
</script>

<template>
  <article class="relative flex flex-col rounded-card bg-surface p-5 has-[a:focus-visible]:outline-2 has-[a:focus-visible]:outline-offset-2 has-[a:focus-visible]:outline-primary lg:p-[22px]" :data-project-id="project.id">
    <h2 class="text-section break-words text-ink">
      <!-- The whole card leads there. -->
      <NuxtLink :to="localePath(`/app/projects/${project.id}`)" class="outline-none after:absolute after:inset-0 after:rounded-card"><bdi>{{ project.name }}</bdi></NuxtLink>
    </h2>
    <p class="text-caption break-words text-muted">
      <bdi>{{ project.contact.name }}</bdi> · {{ t(`projects.billing.${project.billing_type}`) }}
      <template v-if="!['active', 'done'].includes(project.status)"> · <UiStatus>{{ t(`projects.statuses.${project.status}`) }}</UiStatus></template>
    </p>
    <p class="mt-4 text-stat text-ink lg:text-stat-lg"><UiMoney v-bind="project.amounts.paid" /></p>
    <div class="mt-1.5 flex-1">
      <template v-if="isFixed">
        <WorkProgress v-if="price" :percent="percentOf(project.amounts.paid.amount, price.amount)" />
        <p class="mt-1.5 flex flex-wrap justify-between gap-x-4 text-caption text-muted">
          <span>{{ t('projects.received') }}</span>
          <span v-if="price">{{ t('projects.of', { amount: money(price) }) }}</span>
        </p>
      </template>
      <p v-else class="text-caption text-muted">{{ project.hourly_rate ? t('projects.received_hourly', { amount: money(project.hourly_rate) }) : t('projects.received') }}</p>
    </div>
    <p class="mt-4 flex flex-wrap items-baseline justify-between gap-x-4 border-t border-line pt-3">
      <span class="text-button" :class="owed.kind" data-testid="project-owed">{{ owed.text }}</span>
      <span v-if="project.minutes" class="text-caption text-muted" data-testid="project-hours">{{ t('projects.worked', { time: roughly(project.minutes.worked) }) }}</span>
    </p>
  </article>
</template>
