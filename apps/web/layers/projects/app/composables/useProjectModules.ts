const useSwitchedOn = () => useState<string[]>('projects:switched-on', () => [])

/** What empties it, for registerStateReset() in the layer's plugin. */
export function useProjectModulesReset(): () => void {
  const switchedOn = useSwitchedOn()
  return () => void (switchedOn.value = [])
}

/** The modules a new project by the hour switched on for the workspace, until somebody says it is seen, or undoes it. */
export function useProjectModules() {
  const api = useWorkspaceApi()
  const { refresh } = useCapabilities()
  const { currentId } = useWorkspaces()
  const switchedOn = useSwitchedOn()

  async function noteSwitchedOn(keys: string[]): Promise<void> {
    if (!keys.length) return
    switchedOn.value = keys
    await refresh({ fresh: true })
  }

  async function undo(): Promise<void> {
    const workspaceId = currentId.value
    const same = () => currentId.value === workspaceId
    try {
      for (const key of [...switchedOn.value].reverse()) {
        await api.patch(`/modules/${encodeURIComponent(key)}`, { enabled: false }, { workspaceId })
        if (!same()) return
        switchedOn.value = switchedOn.value.filter((item) => item !== key)
      }
    } finally {
      if (same()) void refresh({ fresh: true })
    }
  }

  return { switchedOn, noteSwitchedOn, undo }
}
