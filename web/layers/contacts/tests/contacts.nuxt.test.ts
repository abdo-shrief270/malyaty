import { describe, expect, it, vi } from 'vitest'
import { useContactFilter } from '#imports'
import * as shell from '../../../tests/fixtures/data'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import type { Contact } from '#layers/contacts/app/types/contacts'
import * as data from './fixtures/contacts'
import { ContactsApi, viewer } from './support/contacts-api'
import { arrive, go, holdAnswers, loseAnswers, openPage, pause, toShop, type Page } from './support/view'

// The list of contacts and the page of one, under /app/contacts.
isolateTests()

const { ids } = data
const path = '/en/app/contacts'
const of = (id: string) => `${path}/${id}`
const only = (...keys: string[]) => new ContactsApi(keys)

const add = async (view: Page, values: Record<string, string>, role = 'is_client') => {
  await view.press('add-contact')
  await view.fill(values)
  await view.wrapper.get(`form input[name="${role}"]`).setValue(true)
  await view.submit('contact-form')
}

describe('the list', () => {
  it('is in the navigation for who may see contacts, apart from what is owed', async () => {
    const view = await openPage('/en/app', only('contacts.view'))
    expect(view.wrapper.findAll('a[href="/en/app/contacts"]').length).toBeGreaterThan(0)
    expect(view.wrapper.findAll('a[href="/en/app/dues"]')).toHaveLength(0)
  })

  it('shows who they are and what is open, in words and by currency', async () => {
    const view = await openPage(path, new ContactsApi())
    expect(view.rows('contact')).toEqual([ids.ahmed, ids.delta, ids.mona, ids.sara])
    const delta = view.row('contact', ids.delta)
    expect(delta.text()).toContain('Client and Vendor')
    expect(delta.get('[data-direction="receivable"]').text()).toMatch(/^Owes you.*18,500.*900/s)
    expect(delta.get('[data-direction="payable"]').text()).toMatch(/^You owe.*2,200/s)
    // Nothing is open: nothing is said.
    expect(view.row('contact', ids.sara).find('[data-testid="open-amounts"]').exists()).toBe(false)
    expect(delta.get('a').attributes('href')).toBe(of(ids.delta))
  })

  it('speaks Arabic', async () => {
    const view = await openPage('/app/contacts', new ContactsApi())
    expect(view.wrapper.get('h1').text()).toBe('جهات الاتصال')
    expect(view.row('contact', ids.ahmed).text()).toMatch(/شخص.*لك.*450\.50/s)
  })

  it('says nothing about amounts to who may not see them', async () => {
    const view = await openPage(path, only(...data.contactKeys))
    expect(view.rows('contact')).toHaveLength(4)
    expect(view.has('open-amounts')).toBe(false)
  })

  it('searches in the API, and keeps the text out of the address and the browser', async () => {
    const view = await openPage(path, new ContactsApi())
    await view.wrapper.get('input[name="search"]').setValue('احمد')
    await pause()
    expect(view.rows('contact')).toEqual([ids.ahmed])
    expect(view.asked('/contacts')['filter[search]']).toBe('احمد')
    expect(view.path()).toBe(path)
    expect(JSON.stringify({ ...window.localStorage, ...window.sessionStorage })).not.toContain('احمد')

    await view.wrapper.get('input[name="search"]').setValue('zzz')
    await pause()
    expect(view.text('no-match')).toContain('Nothing matches "')
    await view.use('show-all')
    expect(view.rows('contact')).toHaveLength(4)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('filters by kind and shows the archive', async () => {
    const view = await openPage(path, new ContactsApi())
    await view.wrapper.get('select[name="role"]').setValue('client')
    await settle()
    expect(view.rows('contact')).toEqual([ids.delta, ids.mona])
    await view.wrapper.get('select[name="role"]').setValue('vendor')
    await view.press('show-archived')
    expect(view.asked('/contacts')).toMatchObject({ 'filter[role]': 'vendor', 'filter[is_archived]': 'true' })
    expect(view.rows('contact')).toEqual([ids.old])
  })

  it('loads the next ones and goes on with the first of them', async () => {
    const api = new ContactsApi()
    api.contacts = Array.from({ length: 30 }, (_, n) => data.contact(`01jmany${String(n).padStart(19, '0')}`, `Contact ${n}`, { is_person: true }))
    const view = await openPage(path, api)
    expect(view.rows('contact')).toHaveLength(25)
    await view.use('load-more')
    expect(view.rows('contact')).toHaveLength(30)
    expect(document.activeElement?.textContent).toBe('Contact 25')
  })

  it('offers to add the first one, to who may', async () => {
    const api = new ContactsApi()
    api.contacts = []
    const view = await openPage(path, api)
    expect(view.wrapper.text()).toContain('There are no contacts yet. Add the people')
  })

  it('is only to be read by who may only look', async () => {
    const api = viewer()
    api.contacts = []
    const view = await openPage(path, api)
    expect(view.wrapper.text()).toContain('There are no contacts yet.')
    expect(view.has('add-contact')).toBe(false)
    expect(view.wrapper.text()).not.toContain('Add the people')
  })

  it('can be loaded again after a failure', async () => {
    const api = new ContactsApi().on('GET', '/contacts', fail(500, 'server_error'))
    const view = await openPage(path, api)
    api.on('GET', '/contacts', ok({ data: data.contacts.slice(0, 1), meta: { next_cursor: null } }))
    await view.retry()
    expect(view.rows('contact')).toEqual([ids.ahmed])
    expect(document.activeElement).not.toBe(document.body)
  })

  it('is closed without the permission, and asks for nothing', async () => {
    const api = only('dues.view')
    const view = await openPage(path, api)
    expect(view.has('no-access')).toBe(true)
    expect(api.calls('GET', '/contacts')).toHaveLength(0)
  })

  it('keeps its filters while one contact is looked at, and forgets them elsewhere and in another workspace', async () => {
    const view = await openPage(path, new ContactsApi())
    await view.wrapper.get('select[name="role"]').setValue('client')
    await settle()
    await go(of(ids.delta))
    expect(view.get('back').attributes('href')).toBe(path)
    await go(path)
    expect(view.rows('contact')).toEqual([ids.delta, ids.mona])
    await go('/en/app')
    await go(path)
    expect(view.rows('contact')).toHaveLength(4)
    await view.wrapper.get('select[name="role"]').setValue('client')
    await toShop()
    expect(useContactFilter().value.role).toBe('')
  })

  it('shows nothing of a workspace in the next one, also when its answer comes late', async () => {
    const api = new ContactsApi()
    api.on('GET', '/contacts', ({ headers }) => {
      const isShop = headers['x-workspace-id'] === shell.ids.shop
      return ok({ data: isShop ? [data.contact(ids.sara, 'Of the shop', { is_client: true })] : data.contacts.slice(0, 1), meta: { next_cursor: null } })
    })
    const view = await openPage('/en/app', api)
    const net = holdAnswers('GET', '/contacts')
    await go(path)
    await vi.waitFor(() => expect(net.waiting()).toBe(1), { timeout: 5000 })
    await toShop()
    await net.release()
    await net.release()
    expect(view.wrapper.text()).not.toContain('أحمد سمير')
    net.stop()
  })
})

describe('adding a contact', () => {
  it('sends the fields, says so and opens it', async () => {
    const api = new ContactsApi()
    const view = await openPage(path, api)
    await add(view, { name: ' Karim ', phone: '0100 000 0000' })
    expect(api.calls('POST', '/contacts')).toHaveLength(1)
    expect(api.calls('POST', '/contacts')[0]?.body).toEqual({
      name: 'Karim',
      phone: '0100 000 0000',
      email: null,
      notes: null,
      is_client: true,
      is_vendor: false,
      is_employee: false,
      // Ticked from the start in a personal workspace.
      is_person: true,
      linked_user_id: null,
    })
    expect(view.toasts()).toContain('was added.')
    await arrive(/^\/en\/app\/contacts\/01jnew/)
  })

  it('asks for a name and a role first, and goes to the first field that is wrong', async () => {
    const api = new ContactsApi()
    const view = await openPage(path, api)
    await view.press('add-contact')
    await view.dialog().get('[name="is_person"]').setValue(false)
    await view.submit('contact-form')
    expect(view.text('contact-form')).toContain('Write the name.')
    expect(view.text('contact-form')).toContain('Choose at least one.')
    expect(document.activeElement?.getAttribute('name')).toBe('name')
    expect(api.calls('POST', '/contacts')).toHaveLength(0)
  })

  it('puts what the API refuses at its field', async () => {
    const api = new ContactsApi().on('POST', '/contacts', fail(422, 'validation_failed', { fields: { email: ['This is not an email address.'] } }))
    const view = await openPage(path, api)
    await add(view, { name: 'Karim', email: 'karim' })
    expect(view.text('contact-form')).toContain('This is not an email address.')
    expect(document.activeElement?.getAttribute('name')).toBe('email')
    expect(view.has('contact-form-error')).toBe(false)
  })

  it.each([
    ['a lost answer', () => { throw new TypeError('Failed to fetch') }],
    ['an answer that cannot be read', () => ({ status: 200, body: undefined })],
    ['a server error', () => fail(502, 'server_error')],
  ])('says that it may be there after %s, keeps what was typed and loads the list again', async (_what, answer) => {
    const api = new ContactsApi()
    api.on('POST', '/contacts', ({ body }) => {
      api.contacts = [...api.contacts, data.contact('01jlost0000000000000000001', String(body?.name), { is_client: true })]
      return answer()
    })
    const view = await openPage(path, api)
    await add(view, { name: 'Karim' })
    expect(view.text('contact-unsure')).toContain('Karim')
    expect(view.text('contact-unsure')).toContain('may have been added')
    expect(view.field('name')).toBe('Karim')
    expect(view.rows('contact')).toContain('01jlost0000000000000000001')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('asks before it throws away what was typed', async () => {
    const view = await openPage(path, new ContactsApi())
    await view.press('add-contact')
    await view.fill({ name: 'Karim' })
    await view.press('contact-cancel')
    expect(view.text('unsaved')).toContain('Leave without saving?')
    await view.get('unsaved').get('[data-testid="cancel"]').trigger('click')
    await settle()
    expect(view.field('name')).toBe('Karim')
    await view.press('contact-cancel')
    await view.get('unsaved').get('[data-testid="confirm"]').trigger('click')
    await settle()
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    // The next one starts empty.
    await view.press('add-contact')
    expect(view.field('name')).toBe('')
    await view.press('contact-cancel')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('does not open in the next workspace what was added in the one before', async () => {
    const view = await openPage(path, new ContactsApi())
    const net = holdAnswers('POST', '/contacts')
    await add(view, { name: 'Karim' })
    await toShop()
    const before = view.path()
    await net.release()
    expect(view.path()).toBe(before)
    expect(view.toasts()).not.toContain('Karim')
    net.stop()
  })
})

describe('the page of one', () => {
  it('says how to reach them, who they are and what is open', async () => {
    const view = await openPage(of(ids.ahmed), new ContactsApi())
    expect(view.wrapper.get('h1').text()).toBe('أحمد سمير')
    expect(view.text('contact-roles')).toBe('Person')
    expect(view.get('contact-phone').attributes('href')).toBe('tel:01001234567')
    expect(view.get('contact-email').attributes('href')).toBe('mailto:ahmed@example.com')
    expect(view.text('contact-notes')).toContain('زميل من العمل.')
    expect(view.text('contact-balance')).toContain('Owes you')
    expect(view.text('contact-balance')).toContain('450.50')
    // One amount in the workspace's currency needs no total.
    expect(view.has('contact-net')).toBe(false)
    expect(view.rows('due')).toEqual([ids.dinner])
  })

  it('has the total as the API converts it, and names what is missing from it', async () => {
    const api = new ContactsApi()
    api.dues = [...api.dues, data.due('01jeur00000000000000000001', ids.delta, 'Fair', { amount: { amount: 10000, currency: 'EUR' } })]
    const view = await openPage(of(ids.delta), api)
    expect(view.text('contact-net')).toMatch(/All together, they owe you ?about/)
    expect(view.text('contact-net')).toContain('61,300')
    expect(view.text('unconverted')).toMatch(/Not in the total: .*(EUR|Euro)/)
  })

  it('shows no total when nothing could be converted', async () => {
    const api = new ContactsApi()
    api.rates = {}
    api.dues = [data.due(ids.dinner, ids.mona, 'Dinner', { amount: data.usd(100) })]
    const view = await openPage(of(ids.mona), api)
    expect(view.text('contact-balance')).toContain('Owes you')
    expect(view.text('contact-net')).not.toContain('All together')
    expect(view.has('unconverted')).toBe(true)
  })

  it('carries the largest amount there is', async () => {
    const api = new ContactsApi()
    api.dues = [data.due(ids.dinner, ids.mona, 'All of it', { amount: data.egp(Number.MAX_SAFE_INTEGER) })]
    const view = await openPage(of(ids.mona), api)
    expect(view.text('contact-balance')).toContain('90,071,992,547,409.91')
  })

  it('shows what is over too when asked, the newest first', async () => {
    const view = await openPage(of(ids.ahmed), new ContactsApi())
    await view.press('dues-all')
    expect(view.rows('due')).toEqual([ids.dinner, ids.forgiven, ids.settled])
    expect(view.get('dues-all').attributes('aria-pressed')).toBe('true')
    expect(view.row('due', ids.settled).text()).toContain('Paid in full')
  })

  it('leads to a new amount with this contact', async () => {
    const view = await openPage(of(ids.ahmed), new ContactsApi())
    expect(view.get('add-due').attributes('href')).toBe(`/en/app/dues/new?contact=${ids.ahmed}`)
  })

  it.each([
    { of: 'ahmed', rights: ['transactions.view', 'transactions.create'], ways: ['', '/new'] },
    { of: 'ahmed', rights: ['transactions.view'], ways: ['', null] },
    { of: 'ahmed', rights: ['transactions.create'], ways: [null, null] },
    { of: 'ahmed', rights: [], ways: [null, null] },
    // Nothing is recorded in the archive.
    { of: 'old', rights: ['transactions.view', 'transactions.create'], ways: ['', null] },
  ] as const)('leads from $of to what is recorded with them, and to a new one, with the rights $rights', async ({ of, rights, ways }) => {
    const view = await openPage(`/en/app/contacts/${ids[of]}`, only(...data.contactKeys, ...rights))
    const found = ['contact-transactions', 'contact-add-transaction'].map((way) => (view.has(way) ? view.get(way).attributes('href') : null))
    expect(found).toEqual(ways.map((way) => (way === null ? null : `/en/app/transactions${way}?contact=${ids[of]}`)))
  })

  it('shows no balance and no amounts without the permission, and asks for none', async () => {
    const api = only(...data.contactKeys)
    const view = await openPage(of(ids.ahmed), api)
    expect(view.wrapper.get('h1').text()).toBe('أحمد سمير')
    for (const part of ['contact-balance', 'contact-dues', 'add-due']) expect(view.has(part)).toBe(false)
    expect(api.requests.filter(({ path: asked }) => asked.includes('balance') || asked.includes('dues'))).toEqual([])
  })

  it('has nothing to change for who may only look', async () => {
    const view = await openPage(of(ids.ahmed), viewer())
    expect(view.has('contact')).toBe(true)
    for (const button of ['contact-edit', 'contact-archive', 'contact-delete', 'add-due']) expect(view.has(button)).toBe(false)
  })

  it('names the member they are', async () => {
    const view = await openPage(of(ids.sara), new ContactsApi())
    expect(view.text('contact-linked')).toBe(shell.members[2]!.user!.name)
  })

  it('names nobody it does not know', async () => {
    const api = new ContactsApi()
    api.contacts = api.contacts.map((item) => ({ ...item, linked_user_id: item.id === ids.sara ? '01jgone0000000000000000001' : null }))
    const view = await openPage(of(ids.sara), api)
    expect(view.text('contact-linked')).toBe('Somebody who is or was a member of this workspace')
  })

  it('says when the contact is gone', async () => {
    const view = await openPage(of('01jnobody00000000000000001'), new ContactsApi())
    expect(view.text('gone')).toContain('This contact is not here any more.')
  })

  it('can be loaded again after a failure', async () => {
    const api = new ContactsApi().on('GET', '/contacts/*', fail(500, 'server_error'))
    const view = await openPage(of(ids.ahmed), api)
    expect(view.has('gone')).toBe(false)
    api.on('GET', '/contacts/*', ok({ data: data.contacts[0] }))
    await view.retry()
    expect(view.wrapper.get('h1').text()).toBe('أحمد سمير')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('is closed without the permission', async () => {
    const view = await openPage(of(ids.ahmed), only('dues.view'))
    expect(view.has('no-access')).toBe(true)
  })
})

describe('changing one', () => {
  it('sends only what is different', async () => {
    const api = new ContactsApi()
    const view = await openPage(of(ids.ahmed), api)
    await view.press('contact-edit')
    await view.fill({ phone: '', name: 'أحمد س.' })
    await view.submit('contact-form')
    expect(api.calls('PATCH', `/contacts/${ids.ahmed}`)[0]?.body).toEqual({ name: 'أحمد س.', phone: null })
    expect(view.wrapper.get('h1').text()).toBe('أحمد س.')
    expect(view.has('contact-phone')).toBe(false)
  })

  it('sees that a change was made though no answer came', async () => {
    const api = new ContactsApi()
    const view = await openPage(of(ids.ahmed), api)
    await view.press('contact-edit')
    await view.fill({ name: 'New name' })
    const net = loseAnswers('PATCH', `/contacts/${ids.ahmed}`)
    await view.submit('contact-form')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(view.wrapper.get('h1').text()).toBe('New name')
    net.stop()
  })

  it('says when it cannot know, and keeps what was typed', async () => {
    const api = new ContactsApi()
    const view = await openPage(of(ids.ahmed), api)
    await view.press('contact-edit')
    await view.fill({ name: 'New name' })
    api.on('PATCH', '/contacts/*', fail(503, 'service_unavailable'))
    api.on('GET', '/contacts/*', fail(503, 'service_unavailable'))
    await view.submit('contact-form')
    expect(view.text('contact-unsure')).toContain('your changes may not be saved')
    expect(view.field('name')).toBe('New name')
    expect(view.has('stale')).toBe(true)
  })

  it('does not put back what somebody else changed meanwhile', async () => {
    const api = new ContactsApi()
    const view = await openPage(of(ids.ahmed), api)
    await view.press('contact-edit')
    await view.fill({ name: 'New name' })
    const patch = (contact: Contact): Contact => (contact.id === ids.ahmed ? { ...contact, notes: 'By somebody else' } : contact)
    api.contacts = api.contacts.map(patch)
    let first = true
    api.on('PATCH', '/contacts/*', ({ body }) => {
      if (first) {
        first = false
        return fail(500, 'server_error')
      }
      return ok({ data: { ...patch(data.contacts[0]!), ...body } })
    })
    await view.submit('contact-form')
    expect(view.field('notes')).toBe('By somebody else')
    await view.submit('contact-form')
    expect(api.calls('PATCH', `/contacts/${ids.ahmed}`).at(-1)?.body).toEqual({ name: 'New name' })
  })
})

describe('archiving and deleting', () => {
  it('archives after asking, and restores', async () => {
    const api = new ContactsApi()
    const view = await openPage(of(ids.ahmed), api)
    await view.use('contact-archive')
    expect(view.dialog().text()).toContain('not offered for anything new')
    await view.inDialog('confirm')
    expect(api.calls('PATCH', `/contacts/${ids.ahmed}`)[0]?.body).toEqual({ is_archived: true })
    expect(view.has('contact-archived')).toBe(true)
    // Nothing new is noted with an archived contact.
    expect(view.has('add-due')).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
    await view.use('contact-restore')
    expect(view.has('contact-archived')).toBe(false)
    expect(view.toasts()).toContain('is back in the list')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('deletes and goes back to the list', async () => {
    const api = new ContactsApi()
    const view = await openPage(of(ids.sara), api)
    await view.press('contact-delete')
    await view.inDialog('confirm')
    await arrive(path)
    expect(view.rows('contact')).not.toContain(ids.sara)
  })

  it('offers the archive when something is recorded with them', async () => {
    const api = new ContactsApi()
    const view = await openPage(of(ids.ahmed), api)
    await view.press('contact-delete')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('cannot be deleted')
    expect(view.dialog().get('[data-testid="confirm"]').text()).toBe('Archive')
    await view.inDialog('confirm')
    expect(api.calls('PATCH', `/contacts/${ids.ahmed}`)[0]?.body).toEqual({ is_archived: true })
    expect(view.path()).toBe(of(ids.ahmed))
    expect(view.has('contact-archived')).toBe(true)
  })

  it('offers no archive to who may not change them', async () => {
    const api = new ContactsApi()
    api.contacts = api.contacts.map((item) => ({ ...item, can: { update: false, delete: true } }))
    const view = await openPage(of(ids.ahmed), api)
    await view.press('contact-delete')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('Ask somebody who manages the workspace')
    expect(view.dialog().get('[data-testid="confirm"]').attributes('disabled')).toBeDefined()
  })

  it.each(['DELETE', 'PATCH'])('notices that it was done though the answer of %s got lost', async (method) => {
    const api = new ContactsApi()
    const view = await openPage(of(ids.sara), api)
    const net = loseAnswers(method, `/contacts/${ids.sara}`)
    await view.press(method === 'DELETE' ? 'contact-delete' : 'contact-archive')
    await view.inDialog('confirm')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    if (method === 'DELETE') await arrive(path)
    else expect(view.has('contact-archived')).toBe(true)
    net.stop()
  })

  it('shows why it did not work, where the question is', async () => {
    const api = new ContactsApi().on('PATCH', '/contacts/*', fail(403, 'forbidden'))
    const view = await openPage(of(ids.sara), api)
    await view.press('contact-archive')
    await view.inDialog('confirm')
    expect(view.dialog().find('[role="alert"]').exists()).toBe(true)
  })
})
