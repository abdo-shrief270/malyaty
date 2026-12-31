import { describe, expect, it, vi } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import type { OpenDues } from '#layers/contacts/app/types/contacts'
import { usualRole } from '#layers/contacts/app/utils/contacts'
import * as data from './fixtures/contacts'
import { ContactsApi } from './support/contacts-api'
import { openPage, pause } from './support/view'

// What others owe and what is owed to them, on the home page: two stat tiles and a quick action.
isolateTests()

const { ids, egp } = data
const open: OpenDues = { remaining: egp(3_180_000), count: 2, late: egp(1_200_000), late_count: 1, is_converted: true, unconverted_currencies: [] }
const none: OpenDues = { remaining: egp(0), count: 0, late: egp(0), late_count: 0, is_converted: false, unconverted_currencies: [] }

function homeApi(widgets: Record<string, OpenDues | null>, persona: 'essentials' | 'freelancer' = 'freelancer'): ContactsApi {
  const api = new ContactsApi()
  api.workspaces = [{ ...shell.personal, persona }]
  api.capabilities[shell.ids.personal] = {
    ...api.capabilities[shell.ids.personal]!,
    widgets: Object.keys(widgets).map((key) => ({ key, size: 'sm' as const })),
    quick_actions: ['dues.receivable'],
  }
  api.on('GET', '/dashboard', ({ query }) => ok({ widgets: query.get('keys')!.split(',').map((key) => ({ key, data: widgets[key] ?? null })) }))
  return api
}
async function openHome(api: ContactsApi) {
  const view = await openPage('/en/app', api)
  await vi.waitFor(() => expect(view.wrapper.findAll('[data-widget]').every((widget) => widget.element.children.length > 0)).toBe(true))
  await settle()
  return view
}
const plain = (text: string) => text.replace(/[\u2066-\u2069]/g, '')

describe('the tiles', () => {
  it('say what is open, how much of it is late, and lead to it', async () => {
    const view = await openHome(homeApi({ dues_receivable: open, dues_payable: none }))
    expect(plain(view.text('dues_receivable'))).toMatch(/^They owe you ?about ?EGP ?31,800 ?EGP 12,000 late$/)
    expect(view.text('dues_payable')).toMatch(/^You owe ?EGP ?0$/)
    expect(view.get('dues_payable').attributes('href')).toBe('/en/app/dues?direction=payable')
  })

  it('name the currencies without a rate, and show no zero for them', async () => {
    const view = await openHome(homeApi({ dues_receivable: { ...none, count: 1, late_count: 1, unconverted_currencies: ['USD'] } }))
    expect(view.text('dues_receivable')).toMatch(/^They owe you ?Late: 1 ?No total: no exchange rate for USD$/)
  })

  it('can be tried again alone', async () => {
    const api = homeApi({ dues_receivable: open })
    api.on('GET', '/dashboard', fail(503, 'server_error'))
    const view = await openHome(api)
    expect(view.has('dues_receivable')).toBe(false)
    api.on('GET', '/dashboard', ok({ widgets: [{ key: 'dues_receivable', data: open }] }))
    await view.retry()
    expect(view.text('dues_receivable')).toContain('31,800')
  })
})

describe('the way from the home page', () => {
  it('opens the direction of the tile, and stays where somebody goes after that', async () => {
    const view = await openPage('/en/app/dues?direction=payable', new ContactsApi())
    await vi.waitFor(() => expect(view.path()).toBe('/en/app/dues'))
    expect(view.rows('due')).toEqual([ids.paper])
    await view.press('direction-receivable')
    expect(view.get('direction-receivable').attributes('aria-pressed')).toBe('true')
  })

  it('notes what a client owes', async () => {
    const view = await openHome(homeApi({}))
    const link = view.wrapper.get('a[href="/en/app/dues/new?direction=receivable"]')
    expect(link.text()).toBe('Owed to you')
  })
})

describe('a new contact', () => {
  it.each([
    ['freelancer', 'receivable', 'is_client'],
    ['freelancer', 'payable', null],
    ['essentials', 'payable', 'is_person'],
  ] as const)('for a %s, %s, starts as %s', async (persona, direction, expected) => {
    const api = homeApi({}, persona)
    const view = await openPage(`/en/app/dues/new?direction=${direction}`, api)
    await view.get('contact-picker').setValue('Nile Studio')
    await pause()
    await view.get('contact-options').findAll('[role="option"]').at(-1)!.trigger('click')
    await settle()
    // The form is outside the one the field is in.
    const ticked = [...document.querySelectorAll<HTMLInputElement>('dialog[open] input[type="checkbox"]')].filter((box) => box.checked).map((box) => box.name)
    expect(ticked).toEqual(expected ? [expected] : [])
  })

  it('is guessed nowhere it could be either', () => {
    expect(usualRole('business', 'in')).toBeUndefined()
    expect(usualRole('freelancer')).toBeUndefined()
    expect(usualRole(undefined, 'in')).toBeUndefined()
  })
})
