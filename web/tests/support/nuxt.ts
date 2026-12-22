import { mountSuspended } from '@nuxt/test-utils/runtime'
import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, vi } from 'vitest'
import { clearNuxtState, useNuxtApp, useRouter, useToasts } from '#imports'
import App from '~/app.vue'
import type { FakeApi } from './fake-api'

// Runs the app, or a composable, inside the Nuxt test environment with a FakeApi behind `fetch`.

const realFetch = globalThis.fetch

/** Puts the API behind `fetch`; everything that is not the API keeps the real one. */
export function useFakeApi(api: FakeApi): FakeApi {
  vi.stubGlobal('fetch', async (input: string, init: RequestInit = {}) => {
    const url = String(input)
    if (!/^\/(api\/v1|sanctum)\//.test(url)) return realFetch(input, init)
    const { status, body, headers } = api.handle(init.method ?? 'GET', url, (init.headers ?? {}) as Record<string, string>, (init.body as string | undefined) ?? null)
    return new Response(body === undefined ? null : JSON.stringify(body), { status, headers })
  })
  return api
}

/** Every test starts signed out of everything the one before it did. Call once per file. */
export function isolateTests(): void {
  let wrapper: Awaited<ReturnType<typeof mountSuspended>> | null = null

  beforeEach(async () => {
    // The language messages live in Nuxt's state as well; everything else starts empty.
    clearNuxtState((key) => !key.startsWith('i18n'))
    // A toast of an earlier test still has its timer running, which needs the (empty) list to be there.
    useToasts()
    window.localStorage.clear()
    document.cookie = 'XSRF-TOKEN=test-token'
  })
  afterEach(async () => {
    wrapper?.unmount()
    wrapper = null
    document.body.innerHTML = ''
    vi.unstubAllGlobals()
    vi.useRealTimers()
  })
  mounted = (next) => (wrapper = next)
}
let mounted: (wrapper: Awaited<ReturnType<typeof mountSuspended>>) => void = () => undefined

/** Opens an address in the whole app: middleware, layout and page, as a person would. */
export async function open(path: string, api: FakeApi) {
  useFakeApi(api)
  const { $i18n } = useNuxtApp()
  await $i18n.setLocale(path.startsWith('/en') ? 'en' : 'ar')
  // A page that is already open would not run its middleware again.
  await useRouter().replace('/')
  const wrapper = await mountSuspended(App, { route: path, attachTo: document.body })
  mounted(wrapper)
  await settle()
  return {
    wrapper,
    find: (testId: string) => wrapper.find(`[data-testid="${testId}"]`),
    get: (testId: string) => wrapper.get(`[data-testid="${testId}"]`),
    path: () => useRouter().currentRoute.value.fullPath,
  }
}

/** Labels for the made-up keys of the fixtures, as a feature layer's own i18n files would add them. */
export function addMessages(messages: { ar: Record<string, unknown>; en: Record<string, unknown> }): void {
  const { $i18n } = useNuxtApp()
  $i18n.mergeLocaleMessage('ar', messages.ar)
  $i18n.mergeLocaleMessage('en', messages.en)
}

/** A page of a layer that is not part of this build, in both languages. */
export function addPage(path: string): void {
  const component = { render: () => null }
  useRouter().addRoute({ name: `test${path}___ar`, path, component })
  useRouter().addRoute({ name: `test${path}___en`, path: `/en${path}`, component })
}

/** Waits for the chain of requests and renders that an action sets off. */
export async function settle(): Promise<void> {
  for (let i = 0; i < 8; i++) {
    await flushPromises()
    await new Promise((resolve) => setTimeout(resolve, 0))
  }
}
