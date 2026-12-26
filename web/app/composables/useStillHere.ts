/**
 * Whether the page that sent something is still the one on screen, in the same workspace. Ask it when an answer comes:
 * a late one must not lead anybody to a record of another workspace, or name it there.
 */
export function useStillHere(): () => boolean {
  const { currentId } = useWorkspaces()
  const workspace = currentId.value
  let here = true
  onScopeDispose(() => (here = false))
  return () => here && currentId.value === workspace
}
