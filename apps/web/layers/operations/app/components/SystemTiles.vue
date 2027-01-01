<script setup lang="ts">
import type { SystemReport } from '../types/operations'

// The figures of the system page. What did not answer says so; the others stay.
const props = defineProps<{ report: SystemReport }>()

const { t, locale } = useI18n()
const labels = useAdminLabels()

/** `2 seconds`, `5 minutes`: in the largest unit that says enough. */
function duration(seconds: number): string {
  const [value, unit] = seconds < 90 ? [seconds, 'second'] : seconds < 90 * 60 ? [Math.round(seconds / 60), 'minute'] : seconds < 48 * 3600 ? [Math.round(seconds / 3600), 'hour'] : [Math.round(seconds / 86_400), 'day']
  return new Intl.NumberFormat(intlLocale(locale.value), { style: 'unit', unit, unitDisplay: 'long', numberingSystem: 'latn' }).format(value)
}
/** The mail service counts from midnight in UTC, which is another time of the day here. */
const mailDay = computed(() => {
  const start = new Date(props.report.checked_at)
  start.setUTCHours(0, 0, 0, 0)
  return new Intl.DateTimeFormat(intlLocale(locale.value), { timeStyle: 'short', numberingSystem: 'latn' }).format(start)
})

const tiles = computed(() => {
  const { queue, failed, emails, files } = props.report
  const unknown = { value: '–', note: t('operations.no_answer') }
  const since = t('operations.tiles.mail_since', { time: mailDay.value })
  return {
    waiting: queue.waiting === null ? unknown : { value: labels.count(queue.waiting), note: queue.oldest_seconds === null ? t('operations.tiles.nothing_waits') : t('operations.tiles.oldest', { time: duration(queue.oldest_seconds) }) },
    failed: failed.count === null ? unknown : { value: labels.count(failed.count), note: failed.count && failed.oldest_at ? t('operations.tiles.since', { day: labels.recentDay(platformDay(new Date(failed.oldest_at))) }) : t('operations.tiles.none_failed') },
    emails: emails.today === null ? unknown : emails.limit === null ? { value: labels.count(emails.today), note: since } : { value: t('operations.tiles.of', { count: labels.count(emails.today), limit: labels.count(emails.limit) }), note: since },
    files: files.bytes === null || files.count === null ? unknown : { value: formatBytes(files.bytes, locale.value), note: labels.plural('operations.tiles.files_count', files.count) },
  }
})
const needsLook = computed(() => ({
  waiting: props.report.queue.waiting === null,
  failed: props.report.failed.count !== 0,
  emails: props.report.emails.today === null || (props.report.emails.limit !== null && props.report.emails.today >= props.report.emails.limit),
  files: props.report.files.bytes === null,
}))
</script>

<template>
  <section :aria-label="t('admin.overview.figures')" class="grid grid-cols-2 gap-3.5 lg:grid-cols-4" data-testid="figures">
    <!-- The line under the figure stands out when it needs a look. -->
    <AdminTile v-for="(tile, key) in tiles" :key="key" :label="t(`operations.tiles.${key}`)" :value="tile.value" :note="tile.note" :class="{ '[&>p:last-child]:text-attention': needsLook[key] }" :data-tile="key" />
  </section>
</template>
