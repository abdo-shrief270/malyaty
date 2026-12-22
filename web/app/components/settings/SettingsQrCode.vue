<script setup lang="ts">
import { encode } from 'uqr'

// A QR code drawn as one SVG path, for the `otpauth://` address of two-factor setup. Always dark on white with a
// quiet zone, whatever the theme, so an authenticator app can read it.
const props = defineProps<{ value: string; label: string }>()

const code = computed(() => {
  const { data, size } = encode(props.value, { border: 2 })
  let path = ''
  data.forEach((row, y) => row.forEach((dark, x) => (path += dark ? `M${x} ${y}h1v1h-1z` : '')))
  return { path, size }
})
</script>

<template>
  <svg :viewBox="`0 0 ${code.size} ${code.size}`" class="size-48 rounded-nav bg-white" role="img" :aria-label="label" shape-rendering="crispEdges" data-testid="qr-code">
    <path :d="code.path" class="fill-ink" />
  </svg>
</template>
