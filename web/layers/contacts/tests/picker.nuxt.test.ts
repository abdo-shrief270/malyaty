import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { ContactPicker } from '#components'
import { registerWidgets } from '~/utils/registries'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import type { ContactRole, ContactSummary } from '#layers/contacts/app/types/contacts'
import * as data from './fixtures/contacts'
import { ContactsApi } from './support/contacts-api'
import { holdAnswers, openPage, pause } from './support/view'

// <ContactPicker> as another layer uses it: in a form of its own, here inside a dashboard widget.
isolateTests()

const { ids } = data
const contact = ref<ContactSummary | null>(null)
const required = ref(false)
const role = ref<ContactRole>()
const sent = vi.fn()

beforeEach(() => {
  contact.value = null
  required.value = false
  role.value = undefined
  sent.mockReset()
})

const Form = defineComponent({
  setup: () => () =>
    h('form', { onSubmit: (event: Event) => (event.preventDefault(), sent()) }, [
      h(ContactPicker, { modelValue: contact.value, 'onUpdate:modelValue': (value: ContactSummary | null) => (contact.value = value), label: 'With', required: required.value, role: role.value }),
    ]),
})

async function openForm(api: ContactsApi) {
  registerWidgets({ fx_contact_form: Form })
  api.capabilities[shell.ids.personal] = { ...api.capabilities[shell.ids.personal]!, widgets: [{ key: 'fx_contact_form', size: 'lg' }] }
  const view = await openPage('/en/app', api)
  await vi.waitFor(() => expect(view.has('contact-picker')).toBe(true))
  await settle()
  const input = () => view.get('contact-picker')
  const options = () => view.get('contact-options').findAll('[role="option"]')
  return {
    ...view,
    input,
    options,
    isOpen: () => input().attributes('aria-expanded') === 'true',
    value: () => (input().element as HTMLInputElement).value,
    keys: () => options().map((item) => item.attributes('data-option')),
    marked: () => options().find((item) => item.attributes('id') === input().attributes('aria-activedescendant'))?.attributes('data-option'),
    click: async () => {
      ;(input().element as HTMLElement).focus()
      await input().trigger('click')
      await settle()
    },
    type: async (text: string) => {
      ;(input().element as HTMLElement).focus()
      await input().setValue(text)
      await pause()
    },
    key: async (key: string) => {
      await input().trigger('keydown', { key })
      await settle()
    },
    pick: async (key: string) => {
      await view.get('contact-options').get(`[data-option="${key}"]`).trigger('click')
      await settle()
    },
    leave: async () => {
      await input().trigger('blur')
      await settle()
    },
  }
}

describe('ContactPicker', () => {
  it('asks the API when it opens, and says what it is to a screen reader', async () => {
    const api = new ContactsApi()
    const picker = await openForm(api)
    expect(api.calls('GET', '/contacts')).toHaveLength(0)
    await picker.click()
    expect(picker.keys()).toEqual([ids.ahmed, ids.delta, ids.mona, ids.sara, 'new'])
    expect(picker.input().attributes()).toMatchObject({ role: 'combobox', 'aria-expanded': 'true' })
    expect(picker.input().attributes('aria-controls')).toBe(picker.wrapper.get('[role="listbox"]').attributes('id'))
    expect(picker.wrapper.get(`label[for="${picker.input().attributes('id')}"]`).text()).toContain('With')
  })

  it('chooses with the keyboard, and does not send the form', async () => {
    const picker = await openForm(new ContactsApi())
    await picker.type('delta')
    expect(picker.keys()).toEqual([ids.delta, 'new'])
    expect(picker.marked()).toBe(ids.delta)
    await picker.key('Enter')
    expect(contact.value).toEqual({ id: ids.delta, name: 'Delta Marketing' })
    expect(picker.value()).toBe('Delta Marketing')
    expect(picker.isOpen()).toBe(false)
    expect(sent).not.toHaveBeenCalled()
  })

  it('marks the one with the name that was typed before others that contain it', async () => {
    const api = new ContactsApi()
    api.contacts = [data.contact('a', 'منى عادل', { is_person: true }), data.contact('b', 'منى', { is_person: true })]
    const picker = await openForm(api)
    await picker.type('مني')
    expect(picker.keys()).toEqual(['a', 'b', 'new'])
    expect(picker.marked()).toBe('b')
  })

  it('drops an answer about what was typed before', async () => {
    const picker = await openForm(new ContactsApi())
    const net = holdAnswers('GET', '/contacts')
    await picker.type('delta')
    await picker.type('sara')
    expect(net.waiting()).toBe(2)
    // The first one waits still, and the second is there.
    expect(picker.get('contact-options').text()).toContain('Loading')
    await net.release()
    expect(picker.options()).toHaveLength(0)
    // Enter chooses nothing while the names are about something else.
    await picker.key('Enter')
    expect(contact.value).toBeNull()
    await net.release()
    expect(picker.keys()).toEqual([ids.sara, 'new'])
    net.stop()
  })

  it('offers only the ones with the role that is wanted', async () => {
    role.value = 'vendor'
    const picker = await openForm(new ContactsApi())
    await picker.click()
    expect(picker.keys()).toEqual([ids.delta, 'new'])
  })

  it('keeps an archived one the record has, and offers no other', async () => {
    const api = new ContactsApi()
    api.contacts = [...api.contacts, data.contact('x', 'Other old one', { is_vendor: true, is_archived: true })]
    contact.value = { id: ids.old, name: 'Old Printer Co.' }
    const picker = await openForm(api)
    expect(picker.value()).toBe('Old Printer Co.')
    await picker.click()
    expect(picker.keys()).toContain(ids.old)
    expect(picker.keys()).not.toContain('x')
    await picker.pick(ids.mona)
    await picker.click()
    // The record may go back to it.
    expect(picker.keys()).toContain(ids.old)
  })

  it('can be emptied, unless it is required', async () => {
    contact.value = { id: ids.mona, name: 'منى عادل' }
    const picker = await openForm(new ContactsApi())
    await picker.press('contact-clear')
    expect(contact.value).toBeNull()

    contact.value = { id: ids.mona, name: 'منى عادل' }
    required.value = true
    await settle()
    expect(picker.has('contact-clear')).toBe(false)
    await picker.type('')
    await picker.leave()
    expect(contact.value?.id).toBe(ids.mona)
    expect(picker.value()).toBe('منى عادل')
  })

  it('goes back to the choice when what was typed is left', async () => {
    contact.value = { id: ids.mona, name: 'منى عادل' }
    const picker = await openForm(new ContactsApi())
    await picker.type('zzz')
    expect(picker.get('contact-options').text()).toContain('Nothing matches')
    await picker.leave()
    expect(picker.value()).toBe('منى عادل')
    expect(picker.isOpen()).toBe(false)
  })

  it('says why it could not search, and searches again', async () => {
    const api = new ContactsApi().on('GET', '/contacts', fail(500, 'server_error'))
    const picker = await openForm(api)
    await picker.click()
    expect(picker.get('contact-options').find('[role="alert"]').exists()).toBe(true)
    const working = new ContactsApi()
    api.on('GET', '/contacts', () => working.handle('GET', '/api/v1/contacts', {}, null))
    await picker.press('contact-search-again')
    expect(picker.keys()).toContain(ids.ahmed)
  })

  it('adds one on the spot and chooses it, without sending the form around it', async () => {
    role.value = 'vendor'
    const api = new ContactsApi()
    const picker = await openForm(api)
    await picker.type('Bakery')
    expect(picker.marked()).toBe('new')
    expect(picker.options()[0]!.text()).toMatch(/Add ".*Bakery.*"/)
    await picker.key('Enter')
    const form = document.querySelector<HTMLFormElement>('dialog[open] form')!
    expect(form.querySelector<HTMLInputElement>('[name="name"]')!.value).toBe('Bakery')
    expect(form.querySelector<HTMLInputElement>('[name="is_vendor"]')!.checked).toBe(true)
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()
    expect(api.calls('POST', '/contacts')).toHaveLength(1)
    expect(contact.value?.name).toBe('Bakery')
    expect(picker.value()).toBe('Bakery')
    expect(sent).not.toHaveBeenCalled()
  })

  it('offers no new one to who may not add one', async () => {
    const picker = await openForm(new ContactsApi(['contacts.view']))
    await picker.click()
    expect(picker.keys()).not.toContain('new')
  })

  it('shows the choice, and says why it is closed, without contacts.view', async () => {
    contact.value = { id: ids.mona, name: 'منى عادل' }
    const api = new ContactsApi(['dues.view'])
    const picker = await openForm(api)
    expect(picker.value()).toBe('منى عادل')
    expect(picker.input().attributes('disabled')).toBeDefined()
    expect(picker.wrapper.text()).toContain('does not include contacts')
    expect(api.calls('GET', '/contacts')).toHaveLength(0)
  })
})
