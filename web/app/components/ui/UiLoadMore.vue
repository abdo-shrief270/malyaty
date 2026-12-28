<script setup lang="ts">
// The end of a cursor-paged list (useCursorList()): a "Show more" button while there is a next page, and the
// reason with a way to try again when loading it failed.
withDefaults(defineProps<{ hasMore: boolean; loading?: boolean; error?: unknown }>(), { loading: false, error: undefined })

defineEmits<{ more: [] }>()

const { t } = useI18n()
const describe = useApiErrorMessage()
</script>

<template>
  <div v-if="hasMore || error" class="flex flex-col items-center gap-2 pt-4">
    <p v-if="error" role="alert" class="text-caption font-semibold text-danger">{{ describe(error) }}</p>
    <UiButton v-if="hasMore" variant="secondary" size="sm" :loading="loading" data-testid="load-more" @click="$emit('more')">
      {{ error ? t('states.retry') : t('common.load_more') }}
    </UiButton>
  </div>
</template>
