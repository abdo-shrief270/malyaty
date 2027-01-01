/**
 * A field for words that are kept elsewhere. What is kept there now goes into the field, unless something of one's own is in
 * it, and after a send only when the field still holds exactly what was sent.
 *
 *   const note = useKeptField(() => record.data.value?.note ?? '')
 *   // <AdminTextarea v-model="note.text.value">
 *   const typed = note.text.value
 *   const { ok, value } = await change.run(() => api.patch(path, { note: typed.trim() || null }))
 *   if (ok) await note.sent(typed, () => record.set(value.data))
 */
export function useKeptField(kept: () => string) {
  const text = ref(kept())
  const isDirty = computed(() => text.value.trim() !== kept())
  /** What was sent, while the answer to it takes its place. */
  let typed: string | null = null

  watch(kept, (now, before) => {
    if (typed === null ? text.value.trim() === before : text.value === typed) text.value = now
  })

  /** `apply` puts what the API answered where `kept` reads it. */
  async function sent(what: string, apply: () => void): Promise<void> {
    typed = what
    apply()
    await nextTick()
    typed = null
    // The same words as before, without the spaces around them.
    if (text.value === what) text.value = kept()
  }

  return { text, isDirty, sent }
}
