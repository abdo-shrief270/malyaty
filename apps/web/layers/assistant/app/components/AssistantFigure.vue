<script setup lang="ts">
import type { AssistantFigure } from '../types/assistant'

// The number that answers a question, with what it is made of.
defineProps<{ figure: AssistantFigure }>()
</script>

<template>
  <figure class="w-full max-w-[420px] rounded-card bg-surface px-[18px] pt-4 pb-1.5" data-testid="figure">
    <figcaption class="text-caption text-muted">{{ figure.title }}</figcaption>
    <UiMoney v-if="figure.amount" :amount="figure.amount.amount" :currency="figure.amount.currency" class="text-[2.25rem] leading-snug font-extrabold" />
    <ul>
      <li v-for="(row, index) in figure.rows" :key="index" class="flex min-h-[56px] items-center gap-3 border-b border-line py-1.5 last:border-0">
        <span class="min-w-0 flex-1">
          <span class="block text-row break-words"><bdi>{{ row.label }}</bdi></span>
          <span v-if="row.detail" class="block text-caption text-muted">{{ row.detail }}</span>
        </span>
        <UiMoney :amount="row.amount.amount" :currency="row.amount.currency" class="shrink-0 text-amount" />
      </li>
    </ul>
  </figure>
</template>
