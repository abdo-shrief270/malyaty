import { expect, vi } from 'vitest'
import { useRouter, useWorkspaces } from '#imports'
import * as shell from '../../../../tests/fixtures/data'
import { open, settle } from '../../../../tests/support/nuxt'
import type { TransactionsApi } from './transactions-api'

/** Tests play on the day of the fixtures. Timers stay real. */
export const onFixtureDay = (): void => void vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-22T09:00:00Z') })

/** A page of this layer, with what its tests do on it. */
export async function openPage(path: string, api: TransactionsApi) {
  const view = await open(path, api)
  const dialog = () => view.wrapper.get('dialog[open]')
  const click = async (element: Element) => {
    // As with the keyboard: the button has the focus when it is used.
    ;(element as HTMLElement).focus()
    ;(element as HTMLElement).click()
    await settle()
  }
  const pick = async (input: Element, text: string, waits = false) => {
    const field = input as HTMLInputElement
    field.focus()
    field.click()
    field.value = text
    field.dispatchEvent(new Event('input', { bubbles: true }))
    if (waits) await pause()
    else await settle()
    field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }))
    await settle()
  }
  return {
    ...view,
    click,
    pick,
    dialog,
    press: (testId: string) => click(view.get(testId).element),
    has: (testId: string) => view.find(testId).exists(),
    text: (testId: string) => view.get(testId).text().replace(/\s+/g, ' '),
    /** "Try again", where something did not load. */
    retry: () => click(view.get('error-state').get('button').element),
    inDialog: (testId: string) => click(dialog().get(`[data-testid="${testId}"]`).element),
    /** An account by its name; `field` is account, from or to. */
    account: (field: string, name: string) => pick(view.wrapper.get(`[data-field="${field}"] [data-testid="account-picker"]`).element, name),
    accountName: (field: string) => (view.wrapper.get(`[data-field="${field}"] [data-testid="account-picker"]`).element as HTMLInputElement).value,
    fill: async (values: Record<string, string>) => {
      for (const [name, value] of Object.entries(values)) await view.wrapper.get(`form [name="${name}"]`).setValue(value)
      await settle()
    },
    field: (name: string) => (view.wrapper.get(`form [name="${name}"]`).element as HTMLInputElement).value,
    submit: async (testId: string) => {
      await view.get(testId).trigger('submit')
      await settle()
    },
    rows: () => view.wrapper.findAll('[data-transaction-id]').map((row) => row.attributes('data-transaction-id')),
    row: (id: string) => view.wrapper.get(`[data-transaction-id="${id}"], [data-template-id="${id}"]`),
    rowText: (id: string) => view.wrapper.get(`[data-transaction-id="${id}"], [data-template-id="${id}"]`).text().replace(/[\u2066-\u2069]/g, '').replace(/\s+/g, ' '),
    toasts: () => view.get('toasts').text(),
    /** What the list last asked for. */
    asked: () => Object.fromEntries(api.calls('GET', '/transactions').at(-1)!.query),
  }
}
export type Page = Awaited<ReturnType<typeof openPage>>

/** Waits for another page: its code is loaded when somebody first goes there. */
export async function arrive(path: string | RegExp): Promise<void> {
  await vi.waitFor(() => expect(useRouter().currentRoute.value.fullPath).toMatch(typeof path === 'string' ? new RegExp(`^${path.replace(/[?.]/g, '\\$&')}$`) : path), { timeout: 5000 })
  await settle()
}

/** Follows a link: the ones of a mounted app do nothing in the test environment. */
export async function go(path: string): Promise<void> {
  await useRouter().push(path)
  await arrive(path)
}

/** Tries to leave a page that may ask first. */
export async function leave(path: string): Promise<void> {
  void useRouter().push(path)
  await settle()
}

/** Longer than a list waits for the end of the typing. */
export async function pause(): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve, 450))
  await settle()
}

export async function toShop(): Promise<void> {
  await useWorkspaces().open(shell.ids.shop)
  await settle()
}

/** The API did it, and its answer never arrives. */
export function loseAnswers(method: string, path: string): { stop: () => void } {
  const answer = globalThis.fetch
  vi.stubGlobal('fetch', async (...args: Parameters<typeof fetch>) => {
    const response = await answer(...args)
    if ((args[1]?.method ?? 'GET') === method && String(args[0]).split('?')[0] === `/api/v1${path}`) throw new TypeError('Failed to fetch')
    return response
  })
  return { stop: () => vi.stubGlobal('fetch', answer) }
}

/** The API did it, and its answer arrives when the test says so. */
export function holdAnswers(method: string, path: string): { release: () => Promise<void>; waiting: () => number; stop: () => void } {
  const answer = globalThis.fetch
  const held: (() => void)[] = []
  vi.stubGlobal('fetch', async (...args: Parameters<typeof fetch>) => {
    const response = await answer(...args)
    if ((args[1]?.method ?? 'GET') === method && String(args[0]).split('?')[0] === `/api/v1${path}`) await new Promise<void>((resolve) => held.push(resolve))
    return response
  })
  return {
    release: async () => {
      held.shift()?.()
      await settle()
    },
    waiting: () => held.length,
    stop: () => vi.stubGlobal('fetch', answer),
  }
}
