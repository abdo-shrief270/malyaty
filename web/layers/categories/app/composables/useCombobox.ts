import type { Ref } from 'vue'

export interface ComboboxOptions {
  /** How many options the list shows now. */
  count: () => number
  /** Which one is marked when the list opens or its options change; -1 for none. */
  start: () => number
  choose: (index: number) => void
  /** Stay open after a choice (several values). */
  keepOpen?: boolean
}

const GAP = 6
const MAX_HEIGHT = 340

/**
 * The behaviour of a text field with a list to choose from (the ARIA combobox pattern): focus stays in the field, the
 * arrows mark an option, Enter takes it, Escape and leaving the field close the list. The list is a popover in the
 * browser's top layer, so a dialog or a card around the field does not cut it off; it is placed under the field, or
 * over it where there is more room.
 *
 * The component gives the two template refs, binds `onKeydown` and `hide` (on blur) to the field, and keeps the
 * focus there with `@mousedown.prevent` on the list.
 */
export function useCombobox(field: Ref<HTMLElement | null>, popup: Ref<HTMLElement | null>, options: ComboboxOptions) {
  const open = ref(false)
  const active = ref(-1)
  const listId = useId()
  const optionId = (index: number): string => `${listId}-${index}`
  const activeId = computed(() => (open.value && active.value >= 0 && active.value < options.count() ? optionId(active.value) : undefined))

  // Measured from the field, so the same numbers serve both directions.
  function place(): void {
    if (!field.value || !popup.value) return
    const box = field.value.getBoundingClientRect()
    const height = window.visualViewport?.height ?? window.innerHeight
    const below = height - box.bottom - 2 * GAP
    const above = box.top - 2 * GAP
    const up = below < 220 && above > below
    Object.assign(popup.value.style, {
      left: `${box.left}px`,
      width: `${box.width}px`,
      maxHeight: `${Math.max(120, Math.min(MAX_HEIGHT, up ? above : below))}px`,
      top: up ? 'auto' : `${box.bottom + GAP}px`,
      bottom: up ? `${window.innerHeight - box.top + GAP}px` : 'auto',
    })
  }

  function follow(on: boolean): void {
    const act = on ? 'addEventListener' : 'removeEventListener'
    window[act]('scroll', place, true)
    window[act]('resize', place)
    window.visualViewport?.[act]('resize', place)
  }

  watch(
    open,
    (isOpen) => {
      follow(isOpen)
      if (!isOpen) return
      popup.value?.showPopover?.()
      place()
      reveal()
    },
    { flush: 'post' },
  )
  onBeforeUnmount(() => follow(false))

  function reveal(): void {
    if (activeId.value) document.getElementById(activeId.value)?.scrollIntoView?.({ block: 'nearest' })
  }

  function mark(index: number): void {
    active.value = index
    void nextTick(reveal)
  }

  /** Call when the options changed: another search, an answer that arrived. */
  const restart = (): void => mark(options.start())

  function show(): void {
    if (open.value) return
    open.value = true
    restart()
  }

  function hide(): void {
    open.value = false
  }

  function choose(index: number): void {
    if (index < 0 || index >= options.count()) return
    options.choose(index)
    if (!options.keepOpen) hide()
  }

  function onKeydown(event: KeyboardEvent): void {
    // Enter and the arrows belong to the input method while it is composing a word.
    if (event.isComposing) return
    const count = options.count()
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault()
      if (!open.value) show()
      else if (count) mark(event.key === 'ArrowDown' ? (active.value + 1) % count : (Math.max(active.value, 0) - 1 + count) % count)
    } else if (event.key === 'Enter' && open.value) {
      // Never sends the form around the field while the list is open.
      event.preventDefault()
      choose(active.value)
    } else if (event.key === 'Escape' && open.value) {
      // Closes the list, not the dialog around it.
      event.preventDefault()
      event.stopPropagation()
      hide()
    }
  }

  return { open, active, activeId, listId, optionId, show, hide, choose, restart, place, onKeydown }
}
