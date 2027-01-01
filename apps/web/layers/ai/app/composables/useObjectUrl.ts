import type { MaybeRefOrGetter } from 'vue'

/** An address to show a file of this page with, let go again when the file changes and when the page is left. */
export function useObjectUrl(source: MaybeRefOrGetter<Blob | null>) {
  const url = ref<string | null>(null)
  function release(): void {
    if (url.value) URL.revokeObjectURL(url.value)
    url.value = null
  }
  watch(
    () => toValue(source),
    (blob) => {
      release()
      if (blob) url.value = URL.createObjectURL(blob)
    },
    { immediate: true },
  )
  onRelease(release)
  return readonly(url)
}
