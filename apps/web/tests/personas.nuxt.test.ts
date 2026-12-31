import { describe, expect, it, vi } from 'vitest'
import { useCapabilities } from '#imports'
import { FakeApi, fail, ok } from './support/fake-api'
import { isolateTests, open, settle } from './support/nuxt'
import * as data from './fixtures/data'

// Who a workspace is for: chosen when it is made, and changed in its settings.
isolateTests()

type View = Awaited<ReturnType<typeof open>>
const form = (view: View) => view.get('workspace-form')
const name = (view: View) => form(view).get('input[name="name"]')
const nameOf = (view: View) => (name(view).element as HTMLInputElement).value
const choose = async (view: View, persona: string) => {
  await view.wrapper.get(`[data-testid="persona-${persona}"]`).setValue()
  await settle()
}
const create = async (view: View) => {
  await form(view).trigger('submit')
  await settle()
}
const path = '/en/app/workspaces/new'

describe('a new workspace', () => {
  it('needs nothing but who it is for the first time', async () => {
    const api = new FakeApi()
    api.workspaces = []
    api.on('POST', '/workspaces', () => {
      api.workspaces = [{ ...data.personal, persona: 'freelancer' }]
      return { status: 201, body: { data: api.workspaces[0] } }
    })
    const view = await open(path, api)
    expect(view.wrapper.findAll('[data-testid="persona-choice"] label').map((item) => item.get('.font-bold').text())).toEqual(['Personal', 'Freelance', 'Company'])
    expect(nameOf(view)).toBe('My money')
    await choose(view, 'freelancer')
    expect(nameOf(view)).toBe('My freelance work')
    await create(view)
    expect(api.calls('POST', '/workspaces')[0]?.body).toMatchObject({ type: 'personal', persona: 'freelancer', name: 'My freelance work', base_currency: 'EGP' })
    await vi.waitFor(() => expect(view.path()).not.toBe(path))
  })

  it('keeps the name somebody typed, and asks for the name of a company', async () => {
    const api = new FakeApi().on('POST', '/workspaces', fail(422, 'validation_failed', { fields: { name: ['Write a name.'] } }))
    const view = await open(path, api)
    await choose(view, 'business')
    expect(nameOf(view)).toBe('')
    await name(view).setValue('Nile Studio')
    await choose(view, 'freelancer')
    expect(nameOf(view)).toBe('Nile Studio')
    await choose(view, 'business')
    await create(view)
    expect(api.calls('POST', '/workspaces')[0]?.body).toMatchObject({ type: 'business', persona: 'business', name: 'Nile Studio' })
  })

  it('opens the choices with a default when one of them is refused', async () => {
    const api = new FakeApi().on('POST', '/workspaces', fail(422, 'validation_failed', { fields: { timezone: ['Not a timezone.'] } }))
    const view = await open(path, api)
    expect(view.get('more-choices').attributes('aria-expanded')).toBe('false')
    await create(view)
    expect(view.get('more-choices').attributes('aria-expanded')).toBe('true')
    expect(form(view).text()).toContain('Not a timezone.')
  })
})

describe('the settings', () => {
  const settings = '/en/app/settings/workspace'
  const save = async (view: View) => {
    await view.get('workspace-settings-form').trigger('submit')
    await settle()
  }

  it('change who it is for, and the navigation follows', async () => {
    const api = new FakeApi().on('PATCH', '/workspaces/*', ({ body }) => {
      api.capabilities[data.ids.personal] = data.fullCapabilities
      return ok({ data: { ...data.personal, ...body } })
    })
    const view = await open(settings, api)
    const asked = api.calls('GET', '/me/capabilities').length
    await choose(view, 'freelancer')
    await save(view)
    expect(api.calls('PATCH', `/workspaces/${data.ids.personal}`)[0]?.body).toMatchObject({ persona: 'freelancer' })
    expect(api.calls('GET', '/me/capabilities')).toHaveLength(asked + 1)
    expect(useCapabilities().capabilities.value?.nav).toEqual(data.fullCapabilities.nav)
  })

  it('send it only when it changed, and ask nobody again', async () => {
    const api = new FakeApi().on('PATCH', '/workspaces/*', ({ body }) => ok({ data: { ...data.personal, ...body } }))
    const view = await open(settings, api)
    const asked = api.calls('GET', '/me/capabilities').length
    await save(view)
    expect(api.calls('PATCH', `/workspaces/${data.ids.personal}`)[0]?.body).not.toHaveProperty('persona')
    expect(api.calls('GET', '/me/capabilities')).toHaveLength(asked)
  })

  it('have no such choice for a company', async () => {
    const api = new FakeApi({ ...data.user, last_workspace_id: data.ids.shop })
    const view = await open(settings, api)
    expect(view.find('workspace-settings-form').exists()).toBe(true)
    expect(view.find('persona-choice').exists()).toBe(false)
  })
})
