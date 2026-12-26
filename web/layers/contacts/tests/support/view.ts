import { expect, vi } from 'vitest'
import { useRouter, useWorkspaces } from '#imports'
import * as shell from '../../../../tests/fixtures/data'
import { open, settle } from '../../../../tests/support/nuxt'
import type { ContactsApi } from './contacts-api'

/** A page of this layer, with what its tests do on it. */
export async function openPage(path: string, api: ContactsApi) {
  const view = await open(path, api)
  const dialog = () => view.wrapper.get('dialog[open]')
  const press = async (testId: string) => {
    await view.get(testId).trigger('click')
    await settle()
  }
  return {
    ...view,
    press,
    dialog,
    has: (testId: string) => view.find(testId).exists(),
    text: (testId: string) => view.get(testId).text().replace(/\s+/g, ' '),
    /** As with the keyboard: the button has the focus when it is used. */
    use: async (testId: string) => {
      ;(view.get(testId).element as HTMLElement).focus()
      await press(testId)
    },
    /** "Try again", where something did not load. */
    retry: async () => {
      const button = view.get('error-state').get('button')
      ;(button.element as HTMLElement).focus()
      await button.trigger('click')
      await settle()
    },
    inDialog: async (testId: string) => {
      const button = dialog().get(`[data-testid="${testId}"]`)
      ;(button.element as HTMLElement).focus()
      await button.trigger('click')
      await settle()
    },
    fill: async (values: Record<string, string>) => {
      for (const [name, value] of Object.entries(values)) await view.wrapper.get(`form [name="${name}"]`).setValue(value)
      await settle()
    },
    field: (name: string) => (view.wrapper.get(`form [name="${name}"]`).element as HTMLInputElement).value,
    submit: async (testId: string) => {
      await view.get(testId).trigger('submit')
      await settle()
    },
    rows: (kind: 'contact' | 'due') => view.wrapper.findAll(`[data-${kind}-id]`).map((row) => row.attributes(`data-${kind}-id`)),
    row: (kind: 'contact' | 'due', id: string) => view.wrapper.get(`[data-${kind}-id="${id}"]`),
    toasts: () => view.get('toasts').text(),
    /** What the filters of the lists last asked for. */
    asked: (path: string) => Object.fromEntries(api.calls('GET', path).at(-1)!.query),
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

/** The API did it, and its answer arrives when the test says so. Each call to `release` lets the oldest one go. */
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
