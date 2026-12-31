import { afterEach, describe, expect, it, vi } from 'vitest'
import { useCategories, useRouter, useWorkspaces } from '#imports'
import * as shell from '../../../tests/fixtures/data'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as data from './fixtures/categories'
import { CategoriesApi, viewer } from './support/categories-api'

// The page of the categories, under /app/settings/categories.
isolateTests()
afterEach(() => vi.restoreAllMocks())

const path = '/en/app/settings/categories'
const { ids } = data
type View = Awaited<ReturnType<typeof open>>

const click = async (view: View, testId: string) => {
  await view.get(testId).trigger('click')
  await settle()
}
const dialog = (view: View) => view.wrapper.get('dialog[open]')
const inDialog = async (view: View, testId: string) => {
  await dialog(view).get(`[data-testid="${testId}"]`).trigger('click')
  await settle()
}
const submit = async (view: View) => {
  await dialog(view).get('form').trigger('submit')
  await settle()
}
const row = (view: View, id: string) => view.wrapper.get(`[data-category-id="${id}"]`)
const shown = (view: View) => view.get('categories').findAll('[data-category-id]').map((item) => item.attributes('data-category-id'))
const search = async (view: View, text: string) => {
  await view.wrapper.get('input[name="search"]').setValue(text)
  await settle()
}
const toasts = (view: View) => view.get('toasts').text()

describe('the list', () => {
  it('is a section of the settings for who may see it', async () => {
    const view = await open(path, new CategoriesApi())
    const entry = view.get('settings-nav').get('[data-settings-key="categories"]')
    expect(entry.text()).toBe('Categories and tags')
    expect(entry.attributes('href')).toBe(path)
  })

  it('shows the main categories of one kind, closed, and opens one', async () => {
    const view = await open(path, new CategoriesApi())
    expect(shown(view)).toEqual([ids.food, ids.home, ids.fees, ids.other])
    expect(row(view, ids.food).text()).toContain('Needs')
    expect(row(view, ids.food).text()).toContain('Groceries, Eating out')
    expect(row(view, ids.fees).text()).toContain('Used by the app')

    const toggle = view.get(`category-toggle-${ids.food}`)
    expect(toggle.attributes('aria-expanded')).toBe('false')
    await click(view, `category-toggle-${ids.food}`)
    expect(toggle.attributes('aria-expanded')).toBe('true')
    expect(view.wrapper.find(`#${CSS.escape(toggle.attributes('aria-controls')!)}`).exists()).toBe(true)
    expect(shown(view)).toEqual([ids.food, ids.groceries, ids.eatingOut, ids.home, ids.fees, ids.other])

    await click(view, 'kind-income')
    expect(view.get('kind-income').attributes('aria-pressed')).toBe('true')
    expect(shown(view)).toEqual([ids.salary])
  })

  it('shows a neutral icon for an icon it does not know and for none', async () => {
    const view = await open(path, new CategoriesApi())
    await click(view, `category-toggle-${ids.food}`)
    expect(row(view, ids.groceries).get('[data-icon]').attributes('data-icon')).toBe('shopping-cart')
    for (const id of [ids.eatingOut, ids.other]) {
      expect(row(view, id).get('[data-icon]').attributes('data-icon')).toBe('neutral')
      expect(row(view, id).find('[data-icon] svg').exists()).toBe(true)
    }
  })

  it('searches in both levels and says where else there is a match', async () => {
    const view = await open(path, new CategoriesApi())
    await search(view, 'grocer')
    expect(shown(view)).toEqual([ids.food, ids.groceries])
    await search(view, 'bonus')
    expect(view.find('categories').exists()).toBe(false)
    expect(view.get('no-match').text()).toContain('Nothing matches "bonus".')
    expect(view.wrapper.findAll('[data-testid="look-elsewhere"]').map((item) => item.text())).toEqual(['Show matches in income'])
    await click(view, 'look-elsewhere')
    expect(shown(view)).toEqual([ids.salary, ids.bonus])
    await click(view, 'kind-expense')
    await search(view, 'guitar')
    expect(view.get('look-elsewhere').text()).toBe('Show matches in the archive')
  })

  it('keeps archived ones behind a control', async () => {
    const view = await open(path, new CategoriesApi())
    expect(view.get('show-archived').text()).toBe('Archived (3)')
    await click(view, 'show-archived')
    // Food is not archived itself: it is the heading of what is.
    expect(shown(view)).toEqual([ids.food, ids.oldTaxi, ids.oldHobby, ids.oldLessons])
    expect(row(view, ids.food).find(`[data-testid="category-restore-${ids.food}"]`).exists()).toBe(false)
    await click(view, 'kind-income')
    expect(view.find('show-archived').exists()).toBe(false)
    expect(shown(view)).toEqual([ids.salary])
  })

  it('gives a viewer the list without controls', async () => {
    const view = await open(path, viewer())
    await click(view, `category-toggle-${ids.food}`)
    for (const control of ['add-category', 'order-start', `add-inside-${ids.food}`, `category-edit-${ids.food}`, `category-remove-${ids.food}`]) expect(view.find(control).exists()).toBe(false)
    await click(view, 'show-archived')
    expect(view.find(`category-restore-${ids.oldHobby}`).exists()).toBe(false)
  })

  it('says so to who may not see categories, and asks for nothing', async () => {
    const api = new CategoriesApi([])
    const view = await open(path, api)
    expect(view.find('no-access').exists()).toBe(true)
    expect(api.calls('GET', '/categories')).toHaveLength(0)
    expect(view.get('settings-nav').find('[data-settings-key="categories"]').exists()).toBe(false)
  })

  it('follows `can` for each category, not the role', async () => {
    const none = { update: false, archive: false, delete: false }
    const mine = data.categories.map((item) => ({ ...item, can: item.id === ids.home ? { ...none, update: true } : item.id === ids.other ? { ...none, delete: true } : none }))
    const view = await open(path, new CategoriesApi(['categories.view', 'categories.create', 'categories.update', 'categories.delete'], mine))
    expect(view.find('order-start').exists()).toBe(false)
    expect(view.find(`category-edit-${ids.food}`).exists()).toBe(false)
    expect(view.find(`category-remove-${ids.other}`).exists()).toBe(true)
    await click(view, `category-edit-${ids.home}`)
    expect(dialog(view).find('[data-testid="category-archive"]').exists()).toBe(false)
    expect(dialog(view).find('[data-testid="category-delete"]').exists()).toBe(false)
  })

  it('has its loading, error and empty states', async () => {
    const api = new CategoriesApi().on('GET', '/categories', fail(500, 'server_error'))
    const view = await open(path, api)
    expect(view.find('error-state').exists()).toBe(true)
    api.on('GET', '/categories', ok({ data: [] }))
    await view.get('error-state').get('button').trigger('click')
    expect(view.find('loading').exists()).toBe(true)
    await settle()
    expect(view.get('empty-state').text()).toContain('There are no expense categories.')
    await view.get('empty-state').get('button').trigger('click')
    await settle()
    expect(dialog(view).text()).toContain('New category')
  })

  it('is in Arabic without a prefix', async () => {
    const view = await open('/app/settings/categories', new CategoriesApi())
    expect(view.get('kind-expense').text()).toBe('المصروفات')
    expect(row(view, ids.food).text()).toContain('ضروريات')
  })
})

describe('adding and changing', () => {
  it('adds a category inside another, with its colour and budget group', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, `category-toggle-${ids.food}`)
    await click(view, `add-inside-${ids.food}`)
    const form = dialog(view).get('form')
    expect((form.get('select[name="parent_id"]').element as HTMLSelectElement).value).toBe(ids.food)
    expect((form.get('select[name="budget_group"]').element as HTMLSelectElement).value).toBe('needs')
    // Archived main categories take nothing new, and only main ones can hold others.
    expect(form.get('select[name="parent_id"]').findAll('option').map((option) => option.text())).toEqual(['No, a main category', 'Food', 'Home', 'Bank and card fees', 'Other expenses'])
    await form.get('input[name="name"]').setValue(' Bakery ')
    await inDialog(view, 'icon-toggle')
    await form.get('input[name="icon_search"]').setValue('cak')
    expect(form.get('[data-testid="icon-choice"]').findAll('input[type="radio"]').map((item) => item.attributes('value'))).toEqual(['cake'])
    await form.get('input[value="cake"]').setValue()
    await submit(view)
    expect(api.calls('POST', '/categories')[0]?.body).toEqual({ name: 'Bakery', kind: 'expense', parent_id: ids.food, icon: 'cake', color: '#C2410C', budget_group: 'needs' })
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(view.get('categories').text()).toContain('Bakery')
    expect(toasts(view)).toContain('Bakery was added.')
  })

  it('has no budget group on income', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, 'add-category')
    const form = dialog(view).get('form')
    await form.get('select[name="budget_group"]').setValue('wants')
    await form.get('select[name="kind"]').setValue('income')
    expect(form.find('select[name="budget_group"]').exists()).toBe(false)
    await form.get('input[name="name"]').setValue('Prizes')
    await submit(view)
    expect(api.calls('POST', '/categories')[0]?.body).toEqual({ name: 'Prizes', kind: 'income', parent_id: null, icon: null, color: null, budget_group: null })
    expect(view.get('kind-income').attributes('aria-pressed')).toBe('true')
    expect(view.get('categories').text()).toContain('Prizes')
  })

  it('sends only what changed', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, `category-toggle-${ids.home}`)
    await click(view, `category-edit-${ids.rent}`)
    const form = dialog(view).get('form')
    expect(form.get('[data-testid="icon-current"]').text()).toBe('Key')
    expect(form.get('[data-testid="color-current"]').text()).toBe('Blue')
    await form.get('input[name="name"]').setValue('House rent')
    await form.get('[data-testid="color-choice"] input[aria-label="Teal"]').setValue()
    await submit(view)
    expect(api.calls('PATCH', `/categories/${ids.rent}`)[0]?.body).toEqual({ name: 'House rent', color: '#0F766E' })
    expect(row(view, ids.rent).text()).toContain('House rent')
  })

  it('moves a category to another parent, and keeps one with others inside it where it is', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, `category-edit-${ids.other}`)
    await dialog(view).get('select[name="parent_id"]').setValue(ids.home)
    await submit(view)
    expect(api.calls('PATCH', `/categories/${ids.other}`)[0]?.body).toEqual({ parent_id: ids.home })
    // The one it moved into opens, so it can be seen.
    expect(shown(view)).toEqual([ids.food, ids.home, ids.rent, ids.other, ids.fees])

    await click(view, `category-edit-${ids.food}`)
    for (const field of ['kind', 'parent_id']) expect(dialog(view).get(`select[name="${field}"]`).attributes('disabled')).toBeDefined()
    expect(dialog(view).text()).toContain('It has categories inside it')
  })

  it('offers only the name and the looks of a category the app uses', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, `category-edit-${ids.fees}`)
    expect(dialog(view).find('[data-testid="category-system"]').exists()).toBe(true)
    expect(dialog(view).findAll('select')).toHaveLength(0)
    for (const control of ['category-archive', 'category-delete']) expect(dialog(view).find(`[data-testid="${control}"]`).exists()).toBe(false)
    await dialog(view).get('input[name="name"]').setValue('Bank fees')
    await submit(view)
    expect(api.calls('PATCH', `/categories/${ids.fees}`)[0]?.body).toEqual({ name: 'Bank fees' })
  })

  it('shows refusals in the form', async () => {
    const api = new CategoriesApi().on('POST', '/categories', fail(422, 'validation_failed', { fields: { name: ['The name is required.'] } }))
    const view = await open(path, api)
    await click(view, 'add-category')
    await submit(view)
    expect(dialog(view).text()).toContain('The name is required.')
    api.on('POST', '/categories', fail(409, 'category_limit_reached', { limit: 500 }))
    await submit(view)
    expect(view.get('category-form-error').text()).toContain('as many categories as it can hold')
  })

  it('says that a new one may be there when no answer came back, and shows the list as it is now', async () => {
    const api = new CategoriesApi()
    api.on('POST', '/categories', ({ body }) => {
      api.categories = [...api.categories, { ...data.categories[0]!, id: ids.eid, name: String(body?.name), sort: 9 }]
      throw new TypeError('Failed to fetch')
    })
    const view = await open(path, api)
    await click(view, 'add-category')
    await dialog(view).get('input[name="name"]').setValue('Garden')
    await submit(view)
    expect(view.get('category-unsure').text()).toContain('Garden may have been added.')
    expect(view.find('category-form-error').exists()).toBe(false)
    expect(shown(view)).toContain(ids.eid)
  })

  it.each([fail(500, 'server_error'), fail(503, 'service_unavailable'), { status: 200, body: undefined }])('loads the list again when a change got no answer', async (answer) => {
    const api = new CategoriesApi().on('PATCH', '/categories/*', answer)
    const view = await open(path, api)
    await click(view, `category-edit-${ids.home}`)
    api.categories = api.categories.map((item) => (item.id === ids.home ? { ...item, name: 'House' } : item))
    await dialog(view).get('input[name="name"]').setValue('House')
    await submit(view)
    expect(view.get('category-form-error').exists()).toBe(true)
    expect(row(view, ids.home).text()).toContain('House')
  })

  it('explains that the kind of a used category cannot change', async () => {
    const api = new CategoriesApi().on('PATCH', '/categories/*', fail(409, 'category_in_use'))
    const view = await open(path, api)
    await click(view, `category-edit-${ids.other}`)
    await dialog(view).get('select[name="kind"]').setValue('income')
    await submit(view)
    expect(view.get('category-form-error').text()).toContain('cannot change between income and expense')
  })
})

describe('archiving, restoring and deleting', () => {
  it('archives a category with the ones inside it, after saying so', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, `category-edit-${ids.food}`)
    await inDialog(view, 'category-archive')
    expect(dialog(view).text()).toContain('Archive Food?')
    expect(dialog(view).text()).toContain('The categories inside it (2) go with it.')
    await inDialog(view, 'confirm')
    expect(api.calls('PATCH', `/categories/${ids.food}`)[0]?.body).toEqual({ is_archived: true })
    expect(shown(view)).toEqual([ids.home, ids.fees, ids.other])
    expect(view.get('show-archived').text()).toBe('Archived (6)')
  })

  it('restores, and explains when the parent is archived', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, 'show-archived')
    api.on('PATCH', '/categories/*', fail(409, 'category_parent_archived'))
    await click(view, `category-restore-${ids.oldLessons}`)
    expect(view.get(`category-error-${ids.oldLessons}`).text()).toContain('The category it is inside is archived.')
    api.on('PATCH', '/categories/*', (_request, [id]) => {
      api.categories = api.categories.map((item) => (item.id === id ? { ...item, is_archived: false } : item))
      return ok({ data: api.categories.find((item) => item.id === id) })
    })
    await click(view, `category-restore-${ids.oldHobby}`)
    expect(toasts(view)).toContain('Hobbies is back in the list. What was inside it is still archived.')
    await click(view, 'show-archived')
    expect(shown(view)).toContain(ids.oldHobby)
  })

  it('deletes one nothing uses', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, `category-edit-${ids.other}`)
    await inDialog(view, 'category-delete')
    expect(api.calls('DELETE', `/categories/${ids.other}`)).toHaveLength(0)
    await inDialog(view, 'confirm')
    expect(api.calls('DELETE', `/categories/${ids.other}`)).toHaveLength(1)
    expect(shown(view)).not.toContain(ids.other)
  })

  it('leads from "in use" to the archive', async () => {
    const api = new CategoriesApi().on('DELETE', '/categories/*', fail(409, 'category_in_use'))
    const view = await open(path, api)
    await click(view, `category-edit-${ids.other}`)
    await inDialog(view, 'category-delete')
    await inDialog(view, 'confirm')
    expect(dialog(view).text()).toContain('Other expenses is in use')
    expect(dialog(view).get('[data-testid="confirm"]').text()).toBe('Archive instead')
    await inDialog(view, 'confirm')
    expect(api.calls('PATCH', `/categories/${ids.other}`)[0]?.body).toEqual({ is_archived: true })
    expect(toasts(view)).toContain('Other expenses was archived.')
  })

  it('does not offer the archive to who may not archive it, or when it is there', async () => {
    const api = new CategoriesApi().on('DELETE', '/categories/*', fail(409, 'category_in_use'))
    const view = await open(path, api)
    await click(view, 'show-archived')
    await click(view, `category-edit-${ids.oldTaxi}`)
    await inDialog(view, 'category-delete')
    await inDialog(view, 'confirm')
    expect(dialog(view).text()).toContain('It stays in the archive.')
    expect(dialog(view).get('[data-testid="confirm"]').attributes('disabled')).toBeDefined()
  })

  it('explains that others are inside it', async () => {
    const view = await open(path, new CategoriesApi().on('DELETE', '/categories/*', fail(409, 'category_has_children')))
    await click(view, `category-edit-${ids.food}`)
    await inDialog(view, 'category-delete')
    await inDialog(view, 'confirm')
    expect(dialog(view).text()).toContain('Move or delete them first.')
  })
})

describe('the focus', () => {
  const press = async (view: View, testId: string) => {
    const button = view.get(testId).element as HTMLElement
    button.focus()
    button.click()
    await settle()
  }
  const focused = () => document.activeElement?.getAttribute('data-testid')

  it('goes to the row beside the one that was archived or deleted', async () => {
    const view = await open(path, new CategoriesApi())
    await press(view, `category-edit-${ids.home}`)
    await inDialog(view, 'category-archive')
    await inDialog(view, 'confirm')
    expect(focused()).toBe(`category-toggle-${ids.fees}`)
    await press(view, `category-edit-${ids.other}`)
    await inDialog(view, 'category-delete')
    await inDialog(view, 'confirm')
    expect(focused()).toBe(`category-toggle-${ids.fees}`)
  })

  it('stays with the archive while something is in it, and with the category that moved', async () => {
    const view = await open(path, new CategoriesApi())
    await click(view, 'show-archived')
    await press(view, `category-restore-${ids.oldTaxi}`)
    expect(focused()).toBe(`category-restore-${ids.oldHobby}`)
    await click(view, 'show-archived')
    await press(view, `category-edit-${ids.other}`)
    await dialog(view).get('select[name="kind"]').setValue('income')
    await submit(view)
    expect(shown(view)).toContain(ids.other)
    expect(focused()).toBe(`category-edit-${ids.other}`)
  })

  it('goes to the other button when the order is started and done', async () => {
    const view = await open(path, new CategoriesApi())
    await press(view, 'order-start')
    expect(focused()).toBe('order-done')
    await press(view, 'order-done')
    expect(focused()).toBe('order-start')
  })

  it('goes to the kind when a search is taken elsewhere', async () => {
    const view = await open(path, new CategoriesApi())
    await search(view, 'bonus')
    await press(view, 'look-elsewhere')
    expect(focused()).toBe('kind-income')
  })
})

describe('the order', () => {
  const move = async (view: View, id: string, step: 1 | -1) => {
    await row(view, id).get(`[data-move="${step}"]`).trigger('click')
    await settle()
  }

  it('moves with buttons, sends the whole group and keeps the focus on the row', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, 'order-start')
    expect(row(view, ids.food).get('[data-move="-1"]').attributes('disabled')).toBeDefined()
    expect(row(view, ids.home).get('[data-move="-1"]').attributes('aria-label')).toBe('Move Home up')
    expect(view.find(`category-edit-${ids.home}`).exists()).toBe(false)

    await move(view, ids.home, -1)
    // Hobbies is archived and not on screen, but the API wants it named.
    expect(api.calls('POST', '/categories/reorder')[0]?.body).toEqual({ ids: [ids.home, ids.food, ids.oldHobby, ids.fees, ids.other] })
    expect(shown(view)).toEqual([ids.home, ids.food, ids.fees, ids.other])
    expect(view.get('order-status').text()).toBe('Home: 1 of 4')
    // It is the first now, so "up" is off and "down" has the focus.
    expect(document.activeElement?.getAttribute('aria-label')).toBe('Move Home down')

    await click(view, `category-toggle-${ids.food}`)
    await move(view, ids.eatingOut, -1)
    expect(api.calls('POST', '/categories/reorder')[1]?.body).toEqual({ ids: [ids.eatingOut, ids.groceries, ids.oldTaxi] })
    await click(view, 'order-done')
    expect(view.find(`category-edit-${ids.home}`).exists()).toBe(true)
  })

  it('goes back to the list of the API when it was refused', async () => {
    const api = new CategoriesApi().on('POST', '/categories/reorder', fail(422, 'validation_failed', { fields: { ids: ['...'] } }))
    const view = await open(path, api)
    await click(view, 'order-start')
    await move(view, ids.food, 1)
    expect(shown(view)).toEqual([ids.food, ids.home, ids.fees, ids.other])
    expect(toasts(view)).toContain('The list changed in the meantime.')
  })
})

describe('the shared list', () => {
  it('is loaded once per workspace and emptied when another opens', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    expect(api.calls('GET', '/categories')).toHaveLength(1)
    api.categories = [{ ...data.categories[0]!, name: 'Shop costs' }]
    await view.get('workspace-switcher').trigger('click')
    await view.wrapper.get(`[data-workspace-id="${shell.ids.shop}"]`).trigger('click')
    await vi.waitFor(() => expect(view.path()).toBe('/en/app'))
    expect(useWorkspaces().currentId.value).toBe(shell.ids.shop)
    expect(useCategories().list.value).toBeNull()
    await useRouter().push(path)
    await settle()
    expect(view.get('categories').text()).toContain('Shop costs')
    expect(view.get('categories').text()).not.toContain('Home')
    expect(api.calls('GET', '/categories').at(-1)?.headers['x-workspace-id']).toBe(shell.ids.shop)
  })
})
