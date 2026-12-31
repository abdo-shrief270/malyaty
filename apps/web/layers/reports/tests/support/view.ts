import { open, settle } from '../../../../tests/support/nuxt'
import type { ReportsApi } from './reports-api'

export { arrive, go, holdAnswers, loseAnswers, onFixtureDay, pause, toShop } from '../../../transactions/tests/support/view'

/** What somebody reads, with a space between the parts that stand apart on the screen. */
function textIn(element: Element): string {
  const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT)
  const parts: string[] = []
  while (walker.nextNode()) parts.push(walker.currentNode.textContent ?? '')
  return plain(parts.join(' '))
}
const plain = (text: string): string => text.replace(/[\u2066-\u2069]/g, '').replace(/[\s\u2009]+/g, ' ').trim()

/** A page of this layer, with what its tests do on it. */
export async function openPage(path: string, api: ReportsApi) {
  const view = await open(path, api)
  const click = async (element: Element) => {
    // As with the keyboard: the button has the focus when it is used.
    ;(element as HTMLElement).focus()
    ;(element as HTMLElement).click()
    await settle()
  }
  const part = (selector: string) => view.wrapper.get(selector)
  return {
    ...view,
    click,
    part,
    press: (testId: string) => click(view.get(testId).element),
    has: (testId: string) => view.find(testId).exists(),
    text: (testId: string) => textIn(view.get(testId).element),
    textOf: (selector: string) => textIn(part(selector).element),
    textsOf: (selector: string) => view.wrapper.findAll(selector).map((item) => textIn(item.element)),
    linkOf: (selector: string) => {
      const [path, query] = (part(`${selector} a`).attributes('href') ?? '').split('?')
      return { path, query: Object.fromEntries(new URLSearchParams(query)) }
    },
    choose: async (name: string, value: string) => {
      await part(`select[name="${name}"]`).setValue(value)
      await settle()
    },
    pick: async (testId: string, text: string) => {
      const field = view.get(testId).element as HTMLInputElement
      field.focus()
      field.click()
      field.value = text
      field.dispatchEvent(new Event('input', { bubbles: true }))
      await new Promise((resolve) => setTimeout(resolve, 300))
      await settle()
      field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }))
      await settle()
    },
    /** What a report was last asked. */
    asked: (report: string) => Object.fromEntries(api.calls('GET', `/reports/${report}`).at(-1)!.query),
  }
}
