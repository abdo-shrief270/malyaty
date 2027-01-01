import { vi } from 'vitest'
import { settle, type open } from '../../../../tests/support/nuxt'

export type View = Awaited<ReturnType<typeof open>>

export async function click(view: View, testId: string): Promise<void> {
  await view.get(testId).trigger('click')
  await settle()
}

/** Dialogs stay in the document when they are closed; this is the open one, the topmost when two are. */
export const dialog = (view: View) => view.wrapper.findAll('dialog[open]').at(-1)!

export async function confirm(view: View): Promise<void> {
  await dialog(view).get('[data-testid="confirm"]').trigger('click')
  await settle()
}

/** Text without the invisible isolate marks around names and amounts (utils/isolate.ts). */
export const plain = (text: string): string => text.replace(/[\u2066-\u2069]/g, '')

/**
 * From now on the answers to these calls are made as before and wait until they are let through: what happens while
 * somebody waits. `path` is that of the API, with its query.
 */
export function holdBack(method: string, path: string): () => Promise<void> {
  const answer = globalThis.fetch
  let letThrough = (): void => undefined
  const held = new Promise<void>((resolve) => (letThrough = resolve))
  vi.stubGlobal('fetch', async (input: string, init?: RequestInit) => {
    const response = await answer(input, init)
    if ((init?.method ?? 'GET') === method && String(input).endsWith(`/api/v1${path}`)) await held
    return response
  })
  return async () => {
    letThrough()
    await settle()
  }
}
