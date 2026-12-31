import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { arrive, leave, loseAnswers, onFixtureDay, openPage, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/invoices'
import { InvoicingApi, invoiceViewer } from './support/invoicing-api'

// What is on every invoice, with its logo and the example beside it.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const page = '/en/app/settings/invoices'
const sheet = (view: Page) => view.text('sheet').replace(/[\u2066-\u2069]/g, '')
const patches = (api: InvoicingApi) => api.calls('PATCH', '/invoice-settings').map((call) => call.body)

async function chooseLogo(view: Page, file: File): Promise<void> {
  const input = view.get('logo-file').element as HTMLInputElement
  Object.defineProperty(input, 'files', { value: [file], configurable: true })
  await view.get('logo-file').trigger('change')
  await settle()
}

describe('the invoice details', () => {
  it('show in the example as they are typed, and only what is different is sent', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page, api)
    await view.fill({ business_name: 'Omar Studio', next_number: 'INV-0100', due_days: '7' })
    expect(sheet(view)).toMatch(/Omar Studio.*INV-0100.*December 22, 2026.*December 29, 2026/)
    await view.submit('details-form')
    expect(patches(api)).toEqual([{ business_name: 'Omar Studio', prefix: 'INV-', next_number: 100, digits: 4, due_days: 7 }])
    expect(view.toasts()).toContain('Saved')
    await leave('/en/app/invoices')
    await arrive('/en/app/invoices')
  })

  it('say what is wrong', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page, api)
    await view.fill({ next_number: 'INV-', due_days: '400' })
    await view.submit('details-form')
    expect(view.text('details-form')).toContain('End it with a number')
    expect(view.text('details-form')).toContain('from 0 to 365')
    expect((document.activeElement as HTMLInputElement).name).toBe('next_number')
    expect(patches(api)).toHaveLength(0)
  })

  it('ask before what is typed goes away', async () => {
    const view = await openPage(page, new InvoicingApi())
    await view.fill({ tagline: 'x' })
    await leave('/en/app/invoices')
    expect(view.path()).toBe(page)
    expect(view.text('unsaved')).toContain('not saved')
  })

  it('were saved after all when only the answer got lost', async () => {
    const view = await openPage(page, new InvoicingApi())
    await view.fill({ tagline: 'Apps' })
    loseAnswers('PATCH', '/invoice-settings')
    await view.submit('details-form')
    expect(view.toasts()).toContain('Saved')
    await leave('/en/app/invoices')
    await arrive('/en/app/invoices')
  })

  it('stay as typed when they were not', async () => {
    const api = new InvoicingApi()
    api.on('PATCH', '/invoice-settings', fail(503, 'server_error'))
    const view = await openPage(page, api)
    await view.fill({ tagline: 'Apps' })
    await view.submit('details-form')
    expect(view.has('details-unsure')).toBe(true)
    expect(view.field('tagline')).toBe('Apps')
  })

  it('are only to be read for who does not manage them', async () => {
    const view = await openPage(page, invoiceViewer())
    expect(view.has('read-only')).toBe(true)
    expect(view.wrapper.get('[name="business_name"]').attributes('readonly')).toBeDefined()
    for (const gone of ['details-save', 'logo-change']) expect(view.has(gone)).toBe(false)
  })

  it('are among the settings, for who may see invoices', async () => {
    const view = await openPage(page, new InvoicingApi())
    expect(view.wrapper.find('[data-settings-key="invoices"]').text()).toContain('Invoice details')
  })
})

describe('the logo', () => {
  it('is sent as a file, and shows', async () => {
    const view = await openPage(page, new InvoicingApi())
    const before = globalThis.fetch
    const sent: RequestInit[] = []
    vi.stubGlobal('fetch', async (input: string, init: RequestInit = {}) => {
      if (init.method !== 'PUT') return before(input, init)
      sent.push(init)
      return new Response(JSON.stringify({ data: { ...data.settings, logo: data.logo } }), { status: 200 })
    })
    await chooseLogo(view, new File(['png'], 'logo.png', { type: 'image/png' }))
    expect(((sent[0]!.body as FormData).get('file') as File).name).toBe('logo.png')
    expect(sent[0]!.headers).not.toHaveProperty('Content-Type')
    expect(view.get('logo').attributes('src')).toBe(data.logo.download_url)
    expect(view.has('logo-remove')).toBe(true)
  })

  it('is no other kind of file, and is not too large', async () => {
    const view = await openPage(page, new InvoicingApi())
    await chooseLogo(view, new File(['x'], 'logo.svg', { type: 'image/svg+xml' }))
    expect(view.text('logo-error')).toContain('at most 1 MB')
  })

  it('goes away again', async () => {
    const api = new InvoicingApi()
    api.settings = { ...data.settings, logo: data.logo }
    const view = await openPage(page, api)
    await view.press('logo-remove')
    expect(api.calls('DELETE', '/invoice-settings/logo')).toHaveLength(1)
    expect(view.has('logo')).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
  })
})
