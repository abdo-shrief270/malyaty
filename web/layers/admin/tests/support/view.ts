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

/** Text without the invisible isolate marks around names (utils/isolate.ts). */
export const plain = (text: string): string => text.replace(/[\u2068\u2069]/g, '')
