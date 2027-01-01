<script setup lang="ts">
// The one number a month opens with: what it is, the figure, and a sentence about it.
defineProps<{ label: string; amount: number; currency: string; about?: string }>()
</script>

<template>
  <section aria-live="polite" data-testid="budget-figure">
    <h2 class="text-body text-muted">{{ label }}</h2>
    <AccountFigure :amount="amount" :currency="currency" />
    <p v-if="about" class="text-body text-muted" data-testid="budget-about">{{ about }}</p>
  </section>
</template>
