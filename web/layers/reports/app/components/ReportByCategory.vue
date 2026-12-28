<script setup lang="ts">
import type { ByCategoryReport, ReportCategoryEntry } from '../types/reports'
import type { ReportFilters } from '../composables/useReportFilters'

// Where the money went, or came from: each category with its share as a bar, what is inside it on demand.
const props = defineProps<{ of: ReportFilters }>()

const { t } = useI18n()
const words = useReportWords(props.of)
const links = useReportLinks()
const report = useReport<ByCategoryReport>('by-category', props.of)

const sentence = computed(() => {
  const now = report.data.value
  if (!now) return ''
  const during = words.during(now.period)
  if (!now.total.amount) return t('reports.sentence.alone', { sentence: t(`reports.sentence.no_${now.type}`, { during }) })
  const said = t(`reports.sentence.${now.type}`, { amount: words.money(now.total), during })
  const comparison = words.compared(now.total, now.previous.total, words.before(now.period, now.previous))
  return comparison ? t('reports.sentence.with', { sentence: said, comparison }) : t('reports.sentence.alone', { sentence: said })
})
const previous = computed(() => {
  const now = report.data.value
  if (!now) return null
  const days = words.days(now.previous)
  const { total } = now.previous
  return total.amount ? t(`reports.previous.${now.type}`, { days, amount: words.money(total) }) : t(`reports.previous.no_${now.type}`, { days })
})

const opened = ref<ReadonlySet<string>>(new Set())
function toggle(id: string): void {
  const next = new Set(opened.value)
  if (!next.delete(id)) next.add(id)
  opened.value = next
}

/** The category of the filter. The report then holds only what is recorded there, also in the row of the one around it. */
const narrowedTo = computed(() => props.of.narrowed.value.category)
function entries(category: string | null): string | undefined {
  const now = report.data.value!
  const { category: _own, ...narrowed } = props.of.narrowed.value
  return links.entries({ ...narrowed, type: now.type, days: now.period, category })
}

/** What is inside, after what was recorded in the category itself. */
function inside(entry: ReportCategoryEntry) {
  const own = entry.own_amount.amount ? [{ key: 'own', category: null, name: t('reports.by_category.itself', { name: isolate(entry.category!.name) }), amount: entry.own_amount, share: null }] : []
  return [...own, ...entry.children.map((child) => ({ key: child.category.id, category: child.category, name: child.category.name, amount: child.amount, share: child.share }))]
}
</script>

<template>
  <ReportState :pending="report.pending.value" :error="report.error.value" @retry="report.reload()" @clear="of.clear()">
    <div v-if="report.data.value" class="flex flex-col gap-[18px] lg:gap-[22px]">
      <ReportSentence :text="sentence" :note="previous" />
      <UiCard v-if="report.data.value.categories.length" :title="t('reports.by_category.list')">
        <UiList>
          <li v-for="entry in report.data.value.categories" :key="entry.category?.id ?? 'none'" class="py-3" :data-entry="entry.category?.id ?? 'none'">
            <CategoryShare :category="entry.category" :name="entry.category?.name ?? t('reports.by_category.none')" :amount="entry.amount" :share="entry.share" :to="entries(entry.category && (narrowedTo ?? entry.category.id))" />
            <template v-if="entry.category && entry.children.length">
              <button
                type="button"
                class="ms-14 inline-flex min-h-11 items-center gap-1.5 rounded-nav text-button text-primary hover:text-primary-strong"
                :aria-expanded="opened.has(entry.category.id)"
                :aria-controls="opened.has(entry.category.id) ? `inside-${entry.category.id}` : undefined"
                data-testid="inside"
                @click="toggle(entry.category.id)"
              >
                {{ t('reports.by_category.inside', { count: entry.children.length }) }}
                <span class="sr-only">{{ entry.category.name }}</span>
                <UiIcon name="chevron-down" :size="20" class="transition-transform motion-reduce:transition-none" :class="{ 'rotate-180': opened.has(entry.category.id) }" />
              </button>
              <ul v-if="opened.has(entry.category.id)" :id="`inside-${entry.category.id}`" class="mt-1 flex flex-col gap-1 ps-4 sm:ps-14">
                <li v-for="part in inside(entry)" :key="part.key" class="py-1.5" :data-entry="part.key">
                  <CategoryShare :category="part.category" :name="part.name" :amount="part.amount" :share="part.share" :to="part.category ? entries(part.category.id) : undefined" thin />
                </li>
              </ul>
            </template>
          </li>
        </UiList>
      </UiCard>
      <p v-else class="text-body text-muted" data-testid="report-empty">{{ t(`reports.by_category.empty_${report.data.value.type}`) }}</p>
    </div>
  </ReportState>
</template>
