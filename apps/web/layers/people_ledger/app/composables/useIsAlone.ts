/** A workspace of one person: there is nobody else who could see something. */
export function useIsAlone() {
  const { capabilities } = useCapabilities()
  return computed(() => capabilities.value?.workspace.type === 'personal' && capabilities.value.limits.members?.used === 1)
}
