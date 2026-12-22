import { describe, expect, it } from 'vitest'
import { useRouter } from '#imports'
import { fail, noContent, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as admin from './fixtures/admin'
import { AdminApi } from './support/admin-api'
import { click, confirm, dialog, plain, type View } from './support/view'

isolateTests()

const field = (view: View, name: string) => view.get('plan-form').get(`[name="${name}"]`)
const submit = async (view: View) => {
  await view.get('plan-form').trigger('submit')
  await settle()
}
const proPath = `/en/admin/plans/${admin.ids.pro}`

describe('plans', () => {
  it('lists them with their limits in words', async () => {
    const view = await open('/en/admin/plans', new AdminApi())
    const row = (plan: string, metric: string) => view.wrapper.get(`[data-plan="${plan}"] [data-metric="${metric}"]`).text()
    expect(row('free', 'webhook_events')).toContain('None')
    expect(row('pro_yearly', 'members')).toContain('no limit')
    expect(row('free', 'storage_bytes')).toContain('150 MB')
    expect(view.wrapper.get('[data-plan="free"]').text()).toContain('Default')
  })

  it('never rounds a limit: it is a setting', async () => {
    const plans = [{ ...admin.plans[0]!, limits: { ...admin.plans[0]!.limits, storage_bytes: 1.25 * 1024 ** 3 } }]
    const view = await open('/en/admin/plans', new AdminApi().read('/admin/plans', () => ok({ data: plans })))
    expect(view.wrapper.get('[data-plan="free"] [data-metric="storage_bytes"]').text()).toContain('1.25 GB')
  })

  it('creates one with every metric, null apart from 0, and storage in bytes', async () => {
    const api = new AdminApi().write('POST', '/admin/plans', { status: 201, body: { data: admin.plans[1] } })
    const view = await open('/en/admin/plans/new', api)
    await field(view, 'name').setValue('Starter')
    await field(view, 'key').setValue('starter')
    await field(view, 'limit-ai_credits').setValue('100')
    await field(view, 'limit-storage_bytes').setValue('1.5')
    await field(view, 'limit-webhook_events').setValue('0')
    await field(view, 'unlimited-api_requests').setValue(true)
    // `members` is neither: the form asks instead of guessing "no limit".
    await submit(view)
    expect(api.calls('POST', '/admin/plans')).toHaveLength(0)
    expect(view.get('plan-form').get('[data-metric="members"]').text()).toContain('Type a whole number, or choose no limit.')

    await field(view, 'limit-members').setValue('3')
    expect(view.get('plan-form').get('[data-metric="webhook_events"]').text()).toContain('workspaces on this plan get none')
    await submit(view)
    expect(api.calls('POST', '/admin/plans')[0]?.body).toEqual({
      key: 'starter',
      name: 'Starter',
      is_default: false,
      all_modules: true,
      modules: [],
      limits: { ai_credits: 100, storage_bytes: 1610612736, webhook_events: 0, api_requests: null, members: 3 },
    })
    expect(view.path()).toBe('/en/admin/plans')
  })

  it('is built from the options alone', async () => {
    const api = new AdminApi().on('GET', '/admin/plan-options', ok({ data: { metrics: [{ key: 'fx_rows', period: 'count' }], modules: [] } }))
    const view = await open('/en/admin/plans/new', api)
    expect(view.get('plan-form').findAll('[data-metric]').map((item) => item.attributes('data-metric'))).toEqual(['fx_rows'])
    await view.get('plan-form').get('input[value="chosen"]').setValue()
    expect(view.get('module-choices').text()).toContain('There are no feature modules yet.')
  })

  it('warns when a chosen module lacks one it needs, and adds it', async () => {
    const view = await open('/en/admin/plans/new', new AdminApi())
    await view.get('plan-form').get('input[value="chosen"]').setValue()
    // A core module is always included, so it is not a choice.
    expect(view.get('module-choices').find('[name="module-transactions"]').exists()).toBe(false)
    await field(view, 'module-goals').setValue(true)
    expect(view.get('modules-incomplete').text()).toContain('Goals needs Budgets')
    await click(view, 'add-missing')
    expect(view.find('modules-incomplete').exists()).toBe(false)
    expect((field(view, 'module-budgets').element as HTMLInputElement).checked).toBe(true)
  })

  it('saves an untouched plan as it was, without its key', async () => {
    const api = new AdminApi().write('PATCH', '/admin/plans/*', { body: { data: admin.plans[1] } })
    const view = await open(proPath, api)
    expect(field(view, 'key').attributes('readonly')).toBeDefined()
    await submit(view)
    const { name, is_default, all_modules, modules, limits } = admin.plans[1]!
    expect(api.calls('PATCH', `/admin/plans/${admin.ids.pro}`)[0]?.body).toEqual({ name, is_default, all_modules, modules, limits })
  })

  it('puts the refusals of the API at their fields', async () => {
    const api = new AdminApi().write('PATCH', '/admin/plans/*', fail(422, 'validation_failed', { fields: { 'limits.ai_credits': ['Too much.'], 'modules.0': ['Unknown module.'] } }))
    const view = await open(proPath, api)
    await submit(view)
    expect(view.get('plan-form').get('[data-metric="ai_credits"]').text()).toContain('Too much.')
    expect(view.get('plan-form').text()).toContain('Unknown module.')
    expect(view.get('form-error').text()).toContain('Some of what you entered was not accepted.')
  })

  it.each([
    [{ workspaces: 4 }, 'Open workspaces on it now: 4.'],
    [{ workspaces: 0 }, 'part of its history'],
  ])('explains plan_in_use with %o', async (details, text) => {
    const api = new AdminApi().write('DELETE', '/admin/plans/*', fail(409, 'plan_in_use', details))
    const view = await open(proPath, api)
    await click(view, 'delete-plan')
    expect(plain(dialog(view).text())).toContain('Delete the plan Pro?')
    await confirm(view)
    expect(dialog(view).text()).toContain(text)
  })

  it('deletes a plan nobody uses, and explains why the default one stays', async () => {
    const api = new AdminApi().write('DELETE', '/admin/plans/*', noContent)
    const view = await open(proPath, api)
    await click(view, 'delete-plan')
    await confirm(view)
    expect(view.path()).toBe('/en/admin/plans')
    await useRouter().push(`/en/admin/plans/${admin.ids.free}`)
    await settle()
    expect(view.find('delete-plan').exists()).toBe(false)
    expect(view.get('default-note').text()).toContain('Make another plan the default first.')
    expect(field(view, 'is_default').attributes('disabled')).toBeDefined()
  })
})
