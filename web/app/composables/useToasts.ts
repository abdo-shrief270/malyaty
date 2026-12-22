export type ToastKind = 'info' | 'positive' | 'attention' | 'danger'

export interface Toast {
  id: number
  kind: ToastKind
  message: string
}

let nextId = 1

/**
 * Short messages that confirm something happened ("Invitation sent") or report a failure no screen shows inline.
 * Rendered by <UiToasts /> in the layouts, in a live region so screen readers announce them.
 */
export function useToasts() {
  const toasts = useState<Toast[]>('toasts', () => [])

  function dismiss(id: number): void {
    toasts.value = toasts.value.filter((toast) => toast.id !== id)
  }

  function push(message: string, kind: ToastKind = 'info', timeout = kind === 'danger' ? 10_000 : 6_000): number {
    const id = nextId++
    toasts.value = [...toasts.value, { id, kind, message }]
    if (import.meta.client && timeout > 0) window.setTimeout(() => dismiss(id), timeout)
    return id
  }

  return {
    toasts,
    push,
    dismiss,
    success: (message: string) => push(message, 'positive'),
    error: (message: string) => push(message, 'danger'),
  }
}
