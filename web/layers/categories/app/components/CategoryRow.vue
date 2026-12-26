<script setup lang="ts">
import type { Category } from '../types/categories'

// One category in the list: its icon, name and what it is for, then what may be done with it (`can` of the API). A
// main category with others inside it opens and closes them. While the order is being changed only "up" and "down" show.
const props = withDefaults(
  defineProps<{
    category: Category
    /** The names inside it, shown while it is closed. */
    inside?: string[]
    expanded?: boolean
    /** Always open (a search shows what it found). */
    pinned?: boolean
    /** The id of the list it opens. */
    controls?: string
    ordering?: boolean
    first?: boolean
    last?: boolean
    busy?: boolean
    error?: string | null
  }>(),
  { inside: () => [], expanded: false, pinned: false, controls: undefined, ordering: false, first: false, last: false, busy: false, error: null },
)

defineEmits<{ toggle: []; edit: []; restore: []; remove: []; move: [step: -1 | 1] }>()

const { t } = useI18n()
const opens = computed(() => props.inside.length > 0 && !props.pinned)
const caption = computed(() =>
  [
    props.category.budget_group ? t(`categories.groups.${props.category.budget_group}`) : null,
    props.category.system_key ? t('categories.system') : null,
    props.category.is_archived ? t('categories.archived') : null,
  ]
    .filter(Boolean)
    .join(' · '),
)
</script>

<template>
  <div class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2.5" :class="category.parent_id ? 'min-h-14 ps-4 sm:ps-8' : 'min-h-[68px]'" :data-category-id="category.id">
    <component
      :is="opens ? 'button' : 'div'"
      :type="opens ? 'button' : undefined"
      class="flex min-h-11 min-w-44 flex-1 items-center gap-3 rounded-nav text-start"
      :aria-expanded="opens ? expanded : undefined"
      :aria-controls="opens && expanded ? controls : undefined"
      :data-testid="opens ? `category-toggle-${category.id}` : undefined"
      @click="opens && $emit('toggle')"
    >
      <CategoryIcon :icon="category.icon" :color="category.color" />
      <span class="min-w-0 flex-1">
        <span class="block break-words text-ink" :class="category.parent_id ? 'text-body font-medium' : 'text-row'">{{ category.name }}</span>
        <span v-if="caption" class="block text-caption break-words text-muted">{{ caption }}</span>
        <span v-if="opens && !expanded" class="line-clamp-1 text-caption text-muted">{{ inside.join(t('categories.comma')) }}</span>
      </span>
      <UiIcon v-if="opens" name="chevron-down" :size="22" class="text-muted transition-transform motion-reduce:transition-none" :class="{ 'rotate-180': expanded }" />
    </component>
    <div class="ms-auto flex shrink-0 flex-wrap items-center gap-2 empty:hidden">
      <template v-if="ordering">
        <UiButton variant="secondary" size="sm" icon="arrow-up" :disabled="first" :aria-label="t('categories.order.up_of', { name: category.name })" data-move="-1" @click="$emit('move', -1)"><span class="max-sm:sr-only">{{ t('categories.order.up') }}</span></UiButton>
        <UiButton variant="secondary" size="sm" icon="arrow-down" :disabled="last" :aria-label="t('categories.order.down_of', { name: category.name })" data-move="1" @click="$emit('move', 1)"><span class="max-sm:sr-only">{{ t('categories.order.down') }}</span></UiButton>
      </template>
      <template v-else>
        <UiButton v-if="category.is_archived && category.can.update" variant="secondary" size="sm" :loading="busy" :aria-label="t('categories.restore.of', { name: category.name })" :data-testid="`category-restore-${category.id}`" @click="$emit('restore')">{{ t('categories.restore.action') }}</UiButton>
        <UiButton v-if="category.can.update" variant="secondary" size="sm" :aria-label="t('categories.edit_of', { name: category.name })" :data-testid="`category-edit-${category.id}`" @click="$emit('edit')">{{ t('common.edit') }}</UiButton>
        <!-- Who may change it finds "delete" in the form. -->
        <UiButton v-else-if="category.can.delete" variant="secondary" size="sm" :aria-label="t('categories.remove.of', { name: category.name })" :data-testid="`category-remove-${category.id}`" @click="$emit('remove')">{{ t('common.delete') }}</UiButton>
      </template>
    </div>
    <p v-if="error" role="alert" class="w-full text-caption font-semibold text-danger" :data-testid="`category-error-${category.id}`">{{ error }}</p>
  </div>
</template>
