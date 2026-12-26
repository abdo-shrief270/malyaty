import type { Ref } from 'vue'

/**
 * Gives the keyboard focus to the page (an element with tabindex -1) when what had it went away: the link that led
 * here, or a button of the page that did its work. The next Tab then goes on in the page, not at the top of the app.
 */
export function usePageFocus(root: Ref<HTMLElement | null>): () => Promise<void> {
  async function giveBack(): Promise<void> {
    await nextTick()
    if (isFocusLost()) root.value?.focus({ preventScroll: true })
  }
  // Not on the first page of a visit: there the browser starts at the top, as everybody expects.
  onMounted(() => {
    if ((window.history.state as { back?: unknown } | null)?.back) void giveBack()
  })
  return giveBack
}
