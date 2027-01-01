<script setup lang="ts">
// The frame of a signed-in area: a `surface` side column and the content beside it; on narrow screens the column
// stacks above the content and its navigation folds behind a "Menu" button (docs/06 section 6, "Side navigation").
// The product (/app) and the admin panel (/admin) both build their layout from it.
//
// Slots: `brand` (logo, always visible), `actions` (small controls at the end of the same line), `nav` (everything that folds away on a phone), `banner` (full-width
// notices above the content, such as the impersonation banner), default (the page).
const { t } = useI18n()
const route = useRoute()

const open = ref(false)
const navId = useId()

// Following a link closes the menu on a phone.
watch(() => route.fullPath, () => (open.value = false))
</script>

<template>
  <div class="min-h-dvh lg:flex">
    <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:start-4 focus:top-4 focus:z-50 focus:rounded-full focus:bg-ground focus:px-4 focus:py-3 focus:text-button focus:text-primary">
      {{ t('shell.skip_to_content') }}
    </a>
    <aside class="bg-surface p-4 lg:sticky lg:top-0 lg:flex lg:h-dvh lg:w-[240px] lg:shrink-0 lg:flex-col lg:overflow-y-auto">
      <div class="flex items-center justify-between gap-3">
        <slot name="brand" />
        <div class="flex items-center gap-2">
          <slot name="actions" />
          <button
            type="button"
            class="touch-area inline-flex min-h-10 items-center gap-[7px] rounded-full border border-transparent bg-quiet px-3.5 text-button text-ink lg:hidden"
            :aria-expanded="open"
            :aria-controls="navId"
            data-testid="menu-button"
            @click="open = !open"
          >
            <UiIcon :name="open ? 'x' : 'menu'" :size="20" />
            {{ t('shell.menu') }}
          </button>
        </div>
      </div>
      <div :id="navId" class="mt-4 flex-1 flex-col gap-3 lg:flex" :class="open ? 'flex' : 'hidden'">
        <slot name="nav" />
      </div>
    </aside>
    <div class="flex min-w-0 flex-1 flex-col">
      <slot name="banner" />
      <main id="main" tabindex="-1" class="w-full max-w-[1240px] flex-1 px-5 py-6 lg:px-8 lg:py-7">
        <slot />
      </main>
    </div>
  </div>
</template>
