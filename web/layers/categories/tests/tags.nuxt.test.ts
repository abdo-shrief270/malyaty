import { describe, expect, it, vi } from 'vitest'
import { useRouter } from '#imports'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as data from './fixtures/categories'
import { CategoriesApi, viewer } from './support/categories-api'

// The page of the tags, beside the categories.
isolateTests()

const path = '/en/app/settings/categories/tags'
const { ids } = data
type View = Awaited<ReturnType<typeof open>>

const click = async (view: View, testId: string) => {
  await view.get(testId).trigger('click')
  await settle()
}
const dialog = (view: View) => view.wrapper.get('dialog[open]')
const save = async (view: View, name: string) => {
  await dialog(view).get('input[name="name"]').setValue(name)
  await dialog(view).get('form').trigger('submit')
  await settle()
}
const names = (view: View) => view.get('tags').findAll('[data-tag-id] p').map((item) => item.text())

describe('tags', () => {
  it('is a tab beside the categories, in the same section', async () => {
    const view = await open('/en/app/settings/categories', new CategoriesApi())
    expect(view.get('tab-tags').attributes('href')).toBe(path)
    await useRouter().push(path)
    await settle()
    expect(names(view)).toEqual(['Aswan trip', 'Eid', 'Work'])
    expect(view.get('settings-nav').get('[data-settings-key="categories"]').attributes('aria-current')).toBe('page')
    expect(view.get('tab-tags').attributes('aria-current')).toBe('page')
  })

  it('loads the next page with the cursor', async () => {
    const [first, ...others] = data.tags
    const api = new CategoriesApi().on('GET', '/tags', ({ query }) => (query.get('cursor') ? ok({ data: others, meta: { next_cursor: null } }) : ok({ data: [first], meta: { next_cursor: 'c-2' } })))
    const view = await open(path, api)
    await click(view, 'load-more')
    expect(names(view)).toEqual(['Aswan trip', 'Eid', 'Work'])
    expect(view.find('load-more').exists()).toBe(false)
  })

  it('searches after a pause, and says when nothing matches', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    const search = view.wrapper.get('input[name="search"]')
    await search.setValue('ei')
    await search.setValue('eid')
    await vi.waitFor(() => expect(api.calls('GET', '/tags')).toHaveLength(2))
    await settle()
    expect(api.calls('GET', '/tags')[1]?.query.get('filter[name]')).toBe('eid')
    expect(names(view)).toEqual(['Eid'])
    await search.setValue('zzz')
    await vi.waitFor(() => expect(view.find('no-match').exists()).toBe(true))
    expect(view.get('no-match').text()).toBe('Nothing matches "zzz".')
  })

  it('adds one, and shows why a name was refused', async () => {
    const api = new CategoriesApi().on('POST', '/tags', fail(422, 'validation_failed', { fields: { name: ['There is a tag with this name already.'] } }))
    const view = await open(path, api)
    await click(view, 'add-tag')
    await save(view, 'eid')
    expect(dialog(view).text()).toContain('There is a tag with this name already.')
    api.on('POST', '/tags', ({ body }) => {
      const tag = { ...data.tags[0]!, id: ids.groceries, name: String(body?.name) }
      api.tags = [...api.tags, tag]
      return { status: 201, body: { data: tag } }
    })
    await save(view, ' Ramadan ')
    expect(api.calls('POST', '/tags').at(-1)?.body).toEqual({ name: 'Ramadan' })
    expect(names(view)).toContain('Ramadan')
  })

  it('renames one', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, `tag-rename-${ids.work}`)
    expect(dialog(view).text()).toContain('The name changes on everything that carries this tag.')
    await save(view, 'Office')
    expect(api.calls('PATCH', `/tags/${ids.work}`)[0]?.body).toEqual({ name: 'Office' })
    expect(names(view)).toEqual(['Aswan trip', 'Eid', 'Office'])
  })

  it('warns before it deletes one', async () => {
    const api = new CategoriesApi()
    const view = await open(path, api)
    await click(view, `tag-delete-${ids.eid}`)
    expect(dialog(view).text()).toContain('It is taken off every entry that carries it, for everybody.')
    expect(api.calls('DELETE', `/tags/${ids.eid}`)).toHaveLength(0)
    await dialog(view).get('[data-testid="confirm"]').trigger('click')
    await settle()
    expect(names(view)).toEqual(['Aswan trip', 'Work'])
  })

  it('loads again when the tag was gone already', async () => {
    const api = new CategoriesApi().on('DELETE', '/tags/*', fail(404, 'not_found'))
    const view = await open(path, api)
    await click(view, `tag-delete-${ids.eid}`)
    api.tags = data.tags.slice(0, 1)
    await dialog(view).get('[data-testid="confirm"]').trigger('click')
    await settle()
    expect(names(view)).toEqual(['Aswan trip'])
  })

  it('follows `can` for each tag', async () => {
    const api = new CategoriesApi(['categories.view', 'categories.create', 'categories.update', 'categories.delete'])
    api.tags = data.tags.map((tag) => ({ ...tag, can: { update: tag.id === ids.work, delete: false } }))
    const view = await open(path, api)
    expect(view.wrapper.findAll('[data-testid^="tag-rename"], [data-testid^="tag-delete"]').map((item) => item.attributes('data-testid'))).toEqual([`tag-rename-${ids.work}`])
  })

  it('gives a viewer the list only, and others nothing', async () => {
    const view = await open(path, viewer())
    expect(names(view)).toHaveLength(3)
    expect(view.get('tags').findAll('button')).toHaveLength(0)
    expect(view.find('add-tag').exists()).toBe(false)
  })

  it('says so to who may not see tags', async () => {
    const api = new CategoriesApi([])
    expect((await open(path, api)).find('no-access').exists()).toBe(true)
    expect(api.calls('GET', '/tags')).toHaveLength(0)
  })

  it('has its error and empty states', async () => {
    const api = new CategoriesApi().on('GET', '/tags', fail(500, 'server_error'))
    const view = await open(path, api)
    api.on('GET', '/tags', ok({ data: [], meta: { next_cursor: null } }))
    await view.get('error-state').get('button').trigger('click')
    await settle()
    expect(view.get('empty-state').text()).toContain('There are no tags yet.')
    await view.get('empty-state').get('button').trigger('click')
    await settle()
    expect(dialog(view).text()).toContain('Add a tag')
  })
})
