<script setup lang="ts">
import type { Growth } from '../types/analytics'

// How many people signed up on each day of the range.
const props = defineProps<{ days: Growth['signups'] }>()

const { t } = useI18n()
const labels = useAdminLabels()

const columns = computed(() => props.days.map(({ date, count }) => ({ key: date, name: labels.dayMonth(date), value: count })))
const isEmpty = computed(() => props.days.every((day) => day.count === 0))
</script>

<template>
  <UiEmptyState v-if="isEmpty" :message="t('analytics.growth.no_signups')" />
  <AdminColumnChart v-else :columns="columns" :label="t('analytics.growth.signups')" :name-label="t('analytics.growth.day')" :value-label="t('analytics.growth.people')" :format="labels.count" data-testid="signups" />
</template>
