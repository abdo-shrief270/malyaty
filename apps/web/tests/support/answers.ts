import { vi } from 'vitest'
import { settle } from './nuxt'

// What the network does to an answer. Put them in place after the page is open, over the FakeApi behind `fetch`.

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
