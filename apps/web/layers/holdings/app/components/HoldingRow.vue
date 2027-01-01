<script setup lang="ts">
import type { Holding } from '../types/holdings'

// One thing in a list of them. It opens its page.
defineProps<{ holding: Holding }>()

const localePath = useLocalePath()
const { about } = useHoldingText()
</script>

<template>
  <WorthRow :icon="holdingIcon(holding.type)" :name="holding.name" :about="about(holding)" :amount="holding.worth.amount" :other="holding.worth.base" :is-private="holding.visibility === 'private'" :to="localePath(`/app/worth/${holding.id}`)" :data-holding-id="holding.id" />
</template>
