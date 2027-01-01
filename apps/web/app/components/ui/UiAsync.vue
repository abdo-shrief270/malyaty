<script setup lang="ts">
// The three states every screen handles, in one place: loading, error (with "Try again") and empty; otherwise
// the content. Feed it from useLoad() or useCursorList().
//
//   <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length"
//            :empty-message="t('members.empty')" @retry="list.reload()">
//     ...rows...
//   </UiAsync>
const props = withDefaults(
  defineProps<{
    pending?: boolean
    error?: unknown
    empty?: boolean
    emptyMessage?: string
    skeleton?: 'rows' | 'tiles' | 'card' | 'form' | 'text'
    skeletonCount?: number
  }>(),
  { pending: false, error: undefined, empty: false, emptyMessage: undefined, skeleton: 'rows', skeletonCount: 3 },
)

defineEmits<{ retry: [] }>()

const { t } = useI18n()

// On the home page, a card that has nothing to say yet may wait at the end.
const place = useWidgetPlace()
watchEffect(() => {
  if (!props.pending) place?.says(!props.empty || !!props.error)
})
</script>

<template>
  <slot v-if="pending" name="loading"><UiSkeleton :shape="skeleton" :count="skeletonCount" /></slot>
  <UiErrorState v-else-if="error" :error="error" @retry="$emit('retry')" />
  <slot v-else-if="empty" name="empty"><UiEmptyState :message="emptyMessage ?? t('states.empty')" /></slot>
  <slot v-else />
</template>
