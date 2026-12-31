<script setup lang="ts">
import { ArrowLeftRight, ChartPie, HandCoins, Scale, Users, Wallet } from '@lucide/vue'

// The home page of the site (WP-608). It names only what the product does today: when a package lands, move its line
// from "honest.early" to the features.
definePageMeta({ layout: 'site' })

const { t } = useI18n()
const localePath = useLocalePath()

const features = [
  { key: 'accounts', icon: Wallet },
  { key: 'entry', icon: ArrowLeftRight },
  { key: 'dues', icon: HandCoins },
  { key: 'reports', icon: ChartPie },
  { key: 'together', icon: Users },
  { key: 'check', icon: Scale },
]
const people = ['person', 'freelancer', 'company']
const honest = ['free', 'early', 'accounting', 'bank']

// Made-up amounts, in minor units.
const month = [
  { key: 'in', amount: 1845000, plus: true },
  { key: 'out', amount: 1243000, plus: false },
  { key: 'left', amount: 602000, plus: false },
]
const where = [
  { key: 'home', amount: 700000, share: '56%' },
  { key: 'food', amount: 320000, share: '26%' },
  { key: 'transport', amount: 223000, share: '18%' },
]

useSitePage(() => t('site.home.title'), () => t('site.home.description'))
</script>

<template>
  <div class="mx-auto w-full max-w-6xl px-5 pb-16 lg:px-8">
    <section class="grid items-center gap-10 pt-8 pb-14 lg:grid-cols-[1.15fr_1fr] lg:pt-16 lg:pb-20">
      <div class="flex flex-col items-start gap-5">
        <h1 class="max-w-xl text-[2.25rem] leading-[1.3] font-extrabold text-ink lg:text-[3.25rem]" data-testid="headline">{{ t('site.home.headline') }}</h1>
        <p class="max-w-lg text-section font-normal text-muted">{{ t('site.home.text') }}</p>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
          <UiButton :to="localePath('/auth/register')" data-testid="start">{{ t('site.nav.start') }}</UiButton>
          <span class="text-body text-muted">{{ t('site.home.note') }}</span>
        </div>
      </div>
      <figure :aria-label="t('site.home.example.label')" class="rounded-card bg-surface p-5 lg:p-7">
        <figcaption class="flex items-baseline justify-between gap-4">
          <span class="text-section text-ink">{{ t('site.home.example.month') }}</span>
          <span class="text-caption text-muted">{{ t('site.home.example.caption') }}</span>
        </figcaption>
        <dl class="mt-2">
          <div v-for="row in month" :key="row.key" class="flex items-center justify-between gap-4 border-b border-line py-3">
            <dt class="text-body text-muted">{{ t(`site.home.example.${row.key}`) }}</dt>
            <dd class="text-stat"><UiMoney :amount="row.amount" currency="EGP" :plus="row.plus" /></dd>
          </div>
        </dl>
        <p class="mt-5 text-body font-semibold text-ink">{{ t('site.home.example.where') }}</p>
        <ul class="mt-2 flex flex-col gap-3">
          <li v-for="row in where" :key="row.key">
            <div class="flex items-center justify-between gap-4 text-body text-ink">
              <span>{{ t(`site.home.example.${row.key}`) }}</span>
              <UiMoney :amount="row.amount" currency="EGP" />
            </div>
            <div class="mt-1 h-1.5 rounded-full bg-line"><div class="h-full rounded-full bg-primary" :style="{ width: row.share }" /></div>
          </li>
        </ul>
      </figure>
    </section>

    <section aria-labelledby="features">
      <h2 id="features" class="text-page-title text-ink">{{ t('site.home.features_title') }}</h2>
      <ul class="mt-6 grid gap-x-10 gap-y-8 sm:grid-cols-2 lg:grid-cols-3">
        <li v-for="feature in features" :key="feature.key" class="flex flex-col gap-2">
          <component :is="feature.icon" :size="28" :stroke-width="1.75" class="text-primary" aria-hidden="true" />
          <h3 class="text-section text-ink">{{ t(`site.home.features.${feature.key}.title`) }}</h3>
          <p class="text-body text-muted">{{ t(`site.home.features.${feature.key}.text`) }}</p>
        </li>
      </ul>
    </section>

    <section aria-labelledby="for" class="mt-16 rounded-card bg-surface p-5 lg:p-9">
      <h2 id="for" class="text-page-title text-ink">{{ t('site.home.for_title') }}</h2>
      <dl class="mt-4 grid gap-6 lg:grid-cols-3 lg:gap-10">
        <div v-for="key in people" :key="key">
          <dt class="text-section text-ink">{{ t(`site.home.for.${key}.title`) }}</dt>
          <dd class="mt-1 text-body text-muted">{{ t(`site.home.for.${key}.text`) }}</dd>
        </div>
      </dl>
    </section>

    <section aria-labelledby="honest" class="mt-16 grid gap-6 lg:grid-cols-[1fr_2fr] lg:gap-10">
      <h2 id="honest" class="text-page-title text-ink">{{ t('site.home.honest_title') }}</h2>
      <ul class="flex flex-col">
        <li v-for="key in honest" :key="key" class="border-b border-line py-4 text-body text-ink first:pt-1 last:border-b-0" :data-testid="`honest-${key}`">{{ t(`site.home.honest.${key}`) }}</li>
      </ul>
    </section>

    <section class="mt-16 flex flex-col items-start gap-4 rounded-card bg-primary-soft p-6 lg:flex-row lg:items-center lg:justify-between lg:p-9">
      <div>
        <h2 class="text-page-title text-ink">{{ t('site.home.last_title') }}</h2>
        <p class="text-body text-muted">{{ t('site.home.last_text') }}</p>
      </div>
      <UiButton :to="localePath('/auth/register')">{{ t('site.nav.start') }}</UiButton>
    </section>
  </div>
</template>
