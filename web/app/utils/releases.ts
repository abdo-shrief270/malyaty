import { onScopeDispose } from 'vue'

const releases = new Set<() => void>()

/**
 * Lets go of what a component holds outside itself (object URLs, uploads on their way): when it leaves the screen, and
 * at once when the user or the workspace changes.
 */
export function onRelease(release: () => void): void {
  releases.add(release)
  onScopeDispose(() => {
    releases.delete(release)
    release()
  })
}

/** Called at every change of user and workspace (plugins/shell.ts). */
export function releaseAll(): void {
  for (const release of releases) release()
}
