import type { Page } from '@playwright/test'
import { FakeApi } from '../support/fake-api'

export { FakeApi }

/**
 * Puts a FakeApi in front of every API call of the page, whatever NUXT_PUBLIC_API_BASE the build was made with.
 * The CORS headers matter only when that is another origin.
 */
export async function stubApi(page: Page, api = new FakeApi()): Promise<FakeApi> {
  const { origin } = new URL(process.env.E2E_BASE_URL || 'http://127.0.0.1:3100')
  await page.context().addCookies([{ name: 'XSRF-TOKEN', value: 'test-token', url: origin }])
  await page.route(/\/(api\/v1|sanctum)\//, async (route) => {
    const request = route.request()
    const { status, body, headers } = api.handle(request.method(), request.url(), request.headers(), request.postData())
    await route.fulfill({
      status,
      contentType: 'application/json',
      headers: {
        'Access-Control-Allow-Origin': origin,
        'Access-Control-Allow-Credentials': 'true',
        'Access-Control-Expose-Headers': 'X-Impersonation, X-Impersonation-Expires-At',
        ...headers,
      },
      body: body === undefined ? '' : JSON.stringify(body),
    })
  })
  return api
}

/**
 * Names the made-up navigation keys of the fixtures the way a feature layer does, with `nav.<key>` messages. The
 * build under test holds no such layer, so they go into the running app.
 */
export async function nameNavKeys(page: Page, messages: Record<'ar' | 'en', Record<string, string>>): Promise<void> {
  await page.evaluate((all) => {
    type Composer = { mergeLocaleMessage: (locale: string, messages: unknown) => void }
    const root = document.querySelector('#__nuxt') as unknown as { __vue_app__: { $nuxt: { $i18n: Composer } } }
    const { $i18n } = root.__vue_app__.$nuxt
    $i18n.mergeLocaleMessage('ar', { nav: all.ar })
    $i18n.mergeLocaleMessage('en', { nav: all.en })
  }, messages)
}
