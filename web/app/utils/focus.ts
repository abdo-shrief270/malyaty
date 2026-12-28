/** Whether what had the focus is gone, closed or off: the next Tab would start at the top of the page. */
export function isFocusLost(): boolean {
  const held = document.activeElement
  return !held || held === document.body || held.matches(':disabled') || !!held.closest('dialog:not([open])')
}

/** Gives the focus to `selector`, once the page shows the change, when that change took it away. */
export async function keepFocus(selector: string): Promise<void> {
  await nextTick()
  if (isFocusLost()) document.querySelector<HTMLElement>(selector)?.focus()
}

/**
 * Remembers where a row is among the others on screen, for when the button somebody used goes away with it. Rows carry
 * their id in `attribute`. Call the answer after the change: if the focus is lost, the first button of the row gets
 * it, else that of the one after it, else of the one before, else `otherwise`.
 *
 *   const giveBack = rowPlace('data-tag-id', tag.id, '[data-testid="add-tag"]')
 */
export function rowPlace(attribute: string, id: string, otherwise: string): () => Promise<void> {
  const ids = [...document.querySelectorAll(`[${attribute}]`)].map((row) => row.getAttribute(attribute)!)
  const at = ids.indexOf(id)
  const nearest = at === -1 ? [id] : [...ids.slice(at), ...ids.slice(0, at).reverse()]
  return async () => {
    await nextTick()
    if (!isFocusLost()) return
    for (const near of nearest) {
      const button = document.querySelector<HTMLElement>(`[${attribute}="${near}"] :is(button, a):not(:disabled)`)
      if (button) return button.focus()
    }
    document.querySelector<HTMLElement>(otherwise)?.focus()
  }
}
