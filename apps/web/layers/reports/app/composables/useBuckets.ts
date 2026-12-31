import type { ReportBucket, ReportInterval } from '../types/reports'

/** How many months or weeks a report lists before somebody asks for all. */
const FEW = 12

/** The months or weeks of a report: which ones to show, and what each is called. `isNothing` says that nothing is in one. */
export function useBuckets<T extends ReportBucket>(report: () => { interval: ReportInterval; buckets: T[] } | null, today: Ref<string>, isNothing: (bucket: T) => boolean) {
  const { t, locale } = useI18n()
  const interval = computed(() => report()?.interval ?? 'month')

  /** Without the ones that have not begun, unless something is recorded there. */
  const shown = computed(() => (report()?.buckets ?? []).filter((bucket, index) => index === 0 || bucket.from <= today.value || !isNothing(bucket)))
  const nameOf = (bucket: T): string => formatBucket(bucket, interval.value, locale.value)
  const tickOf = (bucket: T): string => bucketTick(bucket, interval.value, locale.value)
  /** Why its numbers are not those of a whole month or week. */
  const statusOf = (bucket: T): string | null => {
    if (bucket.from <= today.value && today.value < bucket.to) return t('reports.trend.so_far')
    return bucket.is_partial ? t(`reports.trend.partial_${interval.value}`) : null
  }

  const isWhole = ref(false)
  /** The newest first, as in every list. */
  const listed = computed(() => {
    const all = [...shown.value].reverse()
    return isWhole.value ? all : all.slice(0, FEW)
  })
  const hasMore = computed(() => shown.value.length > FEW)

  return { interval, shown, listed, hasMore, isWhole, nameOf, tickOf, statusOf }
}
