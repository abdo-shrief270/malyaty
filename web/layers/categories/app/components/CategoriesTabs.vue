<script setup lang="ts">
// The two pages of the section: categories, and tags beside them.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()

const here = computed(() => barePath(route.path))
const pages = computed(() =>
  [
    { key: 'categories', path: '/app/settings/categories', label: t('categories.title') },
    { key: 'tags', path: '/app/settings/categories/tags', label: t('categories.tags.title') },
  ].map((page) => ({ ...page, to: localePath(page.path), active: here.value === page.path })),
)
</script>

<template>
  <nav :aria-label="t('categories.section')" class="mb-4 border-b border-line">
    <ul class="flex gap-5">
      <li v-for="page in pages" :key="page.key">
        <NuxtLink
          :to="page.to"
          class="-mb-px inline-flex min-h-11 items-center border-b-2 text-body"
          :class="page.active ? 'border-primary font-bold text-primary' : 'border-transparent font-medium text-muted hover:text-ink'"
          :aria-current="page.active ? 'page' : undefined"
          :data-testid="`tab-${page.key}`"
        >
          {{ page.label }}
        </NuxtLink>
      </li>
    </ul>
  </nav>
</template>
