<script setup lang="ts">
import type { DashboardWidget } from '~/composables/useDashboard'

// Home: the dashboard. Its content is whatever `GET /me/capabilities` lists (CLAUDE.md rule 6): quick actions as
// action tiles and widgets on a grid, each looked up by key in the registries feature layers add to. A key no
// layer registered is ignored (docs/04, section 6). With no module providing anything yet, the page says so and
// points at the features page. Each member arranges the widgets for themself (<ArrangeHomeDialog>).
//
// With a hero among the widgets (WidgetLooks) the page opens with it, above the quick actions, and the others follow so that
// no row has a hole and what has nothing to say waits at the end. A member who arranged the page has their own order.
const { t } = useI18n()
const localePath = useLocalePath()
const session = useSession()
const { widgets, quickActions, allHidden, hasHero, isPlaced, isStandard } = useDashboard()
const arranging = ref(false)

useHead({ title: () => t('dashboard.title') })

// Widget sizes on a 12-column grid: four `sm` tiles or two `lg` cards per row on wide screens; on a phone `sm`
// tiles sit two per row and everything else takes the full width. An unknown size is laid out like `md`.
const spans: Record<string, string> = {
  sm: 'col-span-6 lg:col-span-3',
  md: 'col-span-12 md:col-span-6 lg:col-span-4',
  lg: 'col-span-12 lg:col-span-6',
  full: 'col-span-12',
}
const span = (size: string): string => spans[size] ?? 'col-span-12 md:col-span-6 lg:col-span-4'

const wide: Record<number, string> = { 3: 'lg:col-span-3', 4: 'lg:col-span-4', 6: 'lg:col-span-6', 12: 'lg:col-span-12' }

const quiet = useQuietWidgets()
const hero = computed(() => (hasHero.value && looksOfWidget(widgets.value[0]!.key).hero ? widgets.value[0]! : null))
const cells = computed<(DashboardWidget & { span: string })[]>(() => {
  if (!hasHero.value) return widgets.value.map((widget) => ({ ...widget, span: span(widget.size) }))
  // Where the member put the hero further down, it has a row of its own there.
  let list: DashboardWidget[] = widgets.value.filter((widget) => widget !== hero.value).map((widget) => (looksOfWidget(widget.key).hero ? { ...widget, size: 'full' } : widget))
  if (isStandard.value) list = quietLast(list, quiet.value)
  const owner = widgets.value.find(({ key }) => looksOfWidget(key).tile)
  const tile = owner && looksOfWidget(owner.key).tile
  // Second among the tiles.
  if (tile) list.splice(list.findIndex(({ size }) => size === 'sm') + 1, 0, { key: `${owner.key}.tile`, size: 'sm', component: tile })
  const columns = homeColumns(list.map(({ size }) => size))
  return list.map((widget, index) => ({ ...widget, span: `${columns[index]!.phone === 6 ? 'col-span-6' : 'col-span-12'} ${widget.size === 'md' ? 'md:col-span-6' : ''} ${wide[columns[index]!.wide]}` }))
})

// Who has nothing to say is known once they have their answers. They move together, and not under somebody's hands.
const grid = useTemplateRef<HTMLElement>('grid')
const said = new Map<string, boolean>()
let timer: ReturnType<typeof setTimeout> | undefined
function says(key: string, something: boolean): void {
  if (!hasHero.value) return
  said.set(key, something)
  clearTimeout(timer)
  timer = setTimeout(() => {
    if (grid.value?.contains(document.activeElement)) return
    quiet.value = [...quiet.value.filter((one) => !said.has(one)), ...[...said].filter(([, has]) => !has).map(([one]) => one)]
  }, 150)
}
onBeforeUnmount(() => clearTimeout(timer))

const firstName = computed(() => session.user.value?.name.trim().split(/\s+/)[0] ?? '')
</script>

<template>
  <div>
    <UiPageHeader :title="t('dashboard.title')" :caption="firstName ? t('dashboard.greeting', { name: firstName }) : undefined">
      <template #actions>
        <UiButton variant="secondary" icon="sliders" data-testid="arrange-home" @click="arranging = true">{{ t('dashboard.arrange.action') }}</UiButton>
      </template>
    </UiPageHeader>

    <HomeWidget v-if="hero" :widget="hero" calm class="mb-[22px]" data-testid="hero" />

    <section v-if="quickActions.length" class="mb-[22px] grid grid-cols-3 gap-3 sm:flex sm:flex-wrap" :aria-label="t('dashboard.quick_actions')" data-testid="quick-actions">
      <UiActionTile
        v-for="(action, index) in quickActions"
        :key="action.key"
        :label="action.label"
        :icon-component="action.icon"
        :to="action.to"
        :primary="index === 0"
        :data-quick-action="action.key"
        @click="action.run?.()"
      />
    </section>

    <UiSkeleton v-if="!isPlaced" shape="card" />
    <div v-else-if="widgets.length" ref="grid" class="grid grid-cols-12 gap-[18px] lg:gap-[22px]" data-testid="widgets">
      <HomeWidget v-for="cell in cells" :key="cell.key" :widget="cell" :calm="hasHero" :class="cell.span" @says="says(cell.key, $event)" />
    </div>

    <UiEmptyState v-else-if="allHidden" :message="t('dashboard.all_hidden')" :action-label="t('dashboard.arrange.action')" action-icon="sliders" data-testid="all-hidden" @action="arranging = true" />
    <UiEmptyState
      v-else-if="!quickActions.length"
      :message="t('dashboard.empty')"
      :action-label="t('dashboard.empty_action')"
      action-icon="toggle"
      :action-to="localePath('/app/settings/features')"
    />
    <ArrangeHomeDialog v-model:open="arranging" />
  </div>
</template>
