<script setup lang="ts">
// The privacy policy and the terms: a title, an introduction and sections. The page names its sections and what each
// has; the words are `site.<page>.sections.<key>` in both languages.
export interface LegalSection {
  key: string
  text?: boolean
  items?: string[]
  after?: boolean
  contact?: boolean
}

const props = defineProps<{ page: 'privacy' | 'terms'; updatedOn: string; sections: LegalSection[] }>()

const { t, locale } = useI18n()
const operator = useOperator()

const words = computed(() => ({ app: t('app.name'), operator: operator.name.value }))
const say = (key: string): string => t(`site.${props.page}.${key}`, words.value)

useSitePage(() => say('title'), () => say('description'))
</script>

<template>
  <article class="mx-auto w-full max-w-3xl px-5 pt-6 pb-16 lg:px-8 lg:pt-12">
    <h1 class="text-page-title text-ink" data-testid="legal-title">{{ say('title') }}</h1>
    <p class="mt-1 text-caption text-muted">{{ t('site.legal.updated', { date: formatDate(updatedOn, locale) }) }}</p>
    <p class="mt-5 text-body text-ink">{{ say('intro') }}</p>
    <nav class="mt-6 rounded-card bg-surface p-5" :aria-label="t('site.legal.contents')">
      <p class="text-section text-ink">{{ t('site.legal.contents') }}</p>
      <ul class="mt-2 grid gap-x-6 sm:grid-cols-2">
        <li v-for="section in sections" :key="section.key">
          <a :href="`#${section.key}`" class="inline-flex min-h-11 items-center text-body font-medium text-primary hover:text-primary-strong">{{ say(`sections.${section.key}.title`) }}</a>
        </li>
      </ul>
    </nav>
    <section v-for="section in sections" :id="section.key" :key="section.key" class="mt-9 flex scroll-mt-6 flex-col gap-3 text-body text-ink">
      <h2 class="text-section">{{ say(`sections.${section.key}.title`) }}</h2>
      <p v-if="section.text">{{ say(`sections.${section.key}.text`) }}</p>
      <ul v-if="section.items" class="flex list-disc flex-col gap-2 ps-5 marker:text-muted">
        <li v-for="item in section.items" :key="item">{{ say(`sections.${section.key}.items.${item}`) }}</li>
      </ul>
      <p v-if="section.after">{{ say(`sections.${section.key}.after`) }}</p>
      <SiteContact v-if="section.contact" />
    </section>
  </article>
</template>
