import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import { CategoryPicker, TagPicker } from '#components'
import { useCategories } from '#imports'
import { registerWidgets } from '~/utils/registries'
import * as shell from '../../../tests/fixtures/data'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import type { CategoryKind, TagSummary } from '#layers/categories/app/types/categories'
import * as data from './fixtures/categories'
import { CategoriesApi, viewer } from './support/categories-api'

// <CategoryPicker> and <TagPicker> as another layer uses them: in a form of its own, here inside a dashboard widget.
isolateTests()

const { ids } = data
const category = ref<string | null>(null)
const kind = ref<CategoryKind>('expense')
const required = ref(false)
const tags = ref<TagSummary[]>([])
const sent = vi.fn()

beforeEach(() => {
  category.value = null
  kind.value = 'expense'
  required.value = false
  tags.value = []
  sent.mockReset()
})

const Form = defineComponent({
  setup: () => () =>
    h('form', { onSubmit: (event: Event) => (event.preventDefault(), sent()) }, [
      h(CategoryPicker, { modelValue: category.value, 'onUpdate:modelValue': (id: string | null) => (category.value = id), kind: kind.value, required: required.value, label: 'Category' }),
      h(TagPicker, { modelValue: tags.value, 'onUpdate:modelValue': (value: TagSummary[]) => (tags.value = value), label: 'Tags' }),
    ]),
})

async function openForm(api: CategoriesApi) {
  registerWidgets({ fx_form: Form })
  api.capabilities[shell.ids.personal] = { ...api.capabilities[shell.ids.personal]!, widgets: [{ key: 'fx_form', size: 'lg' }] }
  const view = await open('/en/app', api)
  await vi.waitFor(() => expect(view.find('category-picker').exists()).toBe(true))
  await settle()
  const field = (name: 'category' | 'tag') => {
    const input = () => view.get(`${name}-picker`)
    const list = () => view.get(`${name}-options`)
    const options = () => list().findAll('[role="option"]')
    return {
      input,
      list,
      options,
      isOpen: () => input().attributes('aria-expanded') === 'true',
      value: () => (input().element as HTMLInputElement).value,
      keys: () => options().map((item) => item.attributes('data-option')),
      marked: () => options().find((item) => item.attributes('id') === input().attributes('aria-activedescendant'))?.attributes('data-option'),
      click: async () => {
        await input().trigger('click')
        await settle()
      },
      type: async (text: string) => {
        await input().setValue(text)
        await settle()
      },
      press: async (key: string) => {
        await input().trigger('keydown', { key })
        await settle()
      },
      pick: async (key: string) => {
        await list().get(`[data-option="${key}"]`).trigger('click')
        await settle()
      },
      leave: async () => {
        await input().trigger('blur')
        await settle()
      },
    }
  }
  return { view, api, category: field('category'), tag: field('tag') }
}

describe('CategoryPicker', () => {
  it('lists the categories of its kind, children under their parents, without the archived ones', async () => {
    const { category: picker, api } = await openForm(new CategoriesApi())
    expect(api.calls('GET', '/categories')).toHaveLength(1)
    expect(picker.isOpen()).toBe(false)
    await picker.click()
    expect(picker.isOpen()).toBe(true)
    expect(picker.keys()).toEqual([ids.food, ids.groceries, ids.eatingOut, ids.home, ids.rent, ids.fees, ids.interest, ids.other, 'new'])
    expect(picker.input().attributes('aria-controls')).toBe(picker.list().get('[role="listbox"]').attributes('id'))
    // A child says what it is inside of.
    expect(picker.options()[1]!.attributes('aria-label')).toBe('Groceries (Food)')
  })

  it('chooses by typing, the arrows and Enter, and does not send the form', async () => {
    const { category: picker } = await openForm(new CategoriesApi())
    await picker.type('ren')
    expect(picker.keys()).toEqual([ids.home, ids.rent, 'new'])
    // Home is there as the heading of the match; the match is marked.
    expect(picker.marked()).toBe(ids.rent)
    await picker.press('ArrowUp')
    expect(picker.marked()).toBe(ids.home)
    await picker.press('ArrowUp')
    expect(picker.marked()).toBe('new')
    await picker.press('ArrowDown')
    await picker.press('ArrowDown')
    await picker.press('Enter')
    expect(category.value).toBe(ids.rent)
    expect(picker.isOpen()).toBe(false)
    expect(picker.value()).toBe('Rent (Home)')
    expect(sent).not.toHaveBeenCalled()
  })

  it('closes with Escape and when it is left, keeping the choice', async () => {
    category.value = ids.groceries
    const { category: picker } = await openForm(new CategoriesApi())
    expect(picker.value()).toBe('Groceries (Food)')
    await picker.press('ArrowDown')
    expect(picker.marked()).toBe(ids.groceries)
    await picker.press('Escape')
    expect(picker.isOpen()).toBe(false)
    await picker.type('zzz')
    expect(picker.list().text()).toContain('Nothing matches "zzz".')
    await picker.leave()
    expect(picker.isOpen()).toBe(false)
    expect(picker.value()).toBe('Groceries (Food)')
    expect(category.value).toBe(ids.groceries)
  })

  it('can be emptied, unless it is required', async () => {
    category.value = ids.food
    const { category: picker, view } = await openForm(new CategoriesApi())
    await view.get('category-clear').trigger('click')
    expect(category.value).toBeNull()
    category.value = ids.food
    await settle()
    await picker.type('')
    await picker.leave()
    expect(category.value).toBeNull()

    category.value = ids.food
    required.value = true
    await settle()
    expect(view.find('category-clear').exists()).toBe(false)
    await picker.type('')
    await picker.leave()
    expect(category.value).toBe(ids.food)
  })

  it('keeps an archived category the record has, and offers no other archived one', async () => {
    category.value = ids.oldLessons
    const { category: picker } = await openForm(new CategoriesApi())
    expect(picker.value()).toBe('Guitar lessons (Hobbies)')
    await picker.click()
    expect(picker.keys()).toContain(ids.oldLessons)
    expect(picker.keys()).not.toContain(ids.oldTaxi)
    expect(picker.list().get(`[data-option="${ids.oldLessons}"]`).text()).toContain('Archived')
    // Still there after another choice: the record may go back to it.
    await picker.pick(ids.rent)
    await picker.click()
    expect(picker.keys()).toContain(ids.oldLessons)
  })

  it('takes out a value of the other kind when the kind changes', async () => {
    category.value = ids.food
    const { category: picker } = await openForm(new CategoriesApi())
    kind.value = 'income'
    await settle()
    expect(category.value).toBeNull()
    await picker.click()
    expect(picker.keys()).toEqual([ids.salary, ids.bonus, 'new'])
  })

  it('adds a category and chooses it', async () => {
    const { category: picker, api } = await openForm(new CategoriesApi())
    await picker.type('Bakery')
    expect(picker.marked()).toBe('new')
    expect(picker.options()[0]!.text()).toBe('Add "Bakery"')
    await picker.press('Enter')
    const form = document.querySelector<HTMLFormElement>('dialog[open] form')!
    expect(form.querySelector<HTMLInputElement>('input[name="name"]')!.value).toBe('Bakery')
    // The entry is an expense, so there is no choice of kind.
    expect(form.querySelector('select[name="kind"]')).toBeNull()
    form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }))
    await settle()
    expect(api.calls('POST', '/categories')[0]?.body).toMatchObject({ name: 'Bakery', kind: 'expense' })
    expect(picker.value()).toBe('Bakery')
    expect(useCategories().find(category.value)?.name).toBe('Bakery')
    expect(document.querySelector('dialog[open]')).toBeNull()
    expect(sent).not.toHaveBeenCalled()
  })

  it('offers no new category to who may not add one', async () => {
    const { category: picker } = await openForm(viewer())
    await picker.click()
    expect(picker.keys()).not.toContain('new')
  })

  it('asks again for a category it does not know', async () => {
    const [first, ...others] = data.categories
    const api = new CategoriesApi(data.allKeys, others)
    const { category: picker } = await openForm(api)
    api.categories = [first!, ...others]
    category.value = ids.food
    await settle()
    expect(picker.value()).toBe('Food')
    category.value = ids.eid
    await settle()
    expect(picker.value()).toBe('Unknown category')
    expect(api.calls('GET', '/categories')).toHaveLength(3)
  })

  it('has its error state in the list, and says so to who may not see categories', async () => {
    const api = new CategoriesApi().on('GET', '/categories', fail(500, 'server_error'))
    const { category: picker } = await openForm(api)
    await picker.click()
    expect(picker.list().find('[data-testid="error-state"]').exists()).toBe(true)
    api.on('GET', '/categories', ok({ data: data.categories }))
    await picker.list().get('button').trigger('click')
    await settle()
    expect(picker.keys()).toContain(ids.food)
  })

  it('is off, with the reason, without `categories.view`', async () => {
    const { category: picker, tag, view, api } = await openForm(new CategoriesApi([]))
    for (const field of [picker, tag]) expect(field.input().attributes('disabled')).toBeDefined()
    expect(view.wrapper.text()).toContain('Your role in this workspace does not include categories and tags.')
    expect(api.requests.filter((request) => /categories|tags/.test(request.path))).toHaveLength(0)
  })
})

describe('TagPicker', () => {
  const searched = async (api: CategoriesApi, name: string) => {
    await vi.waitFor(() => expect(api.calls('GET', '/tags').at(-1)?.query.get('filter[name]')).toBe(name))
    await settle()
  }

  it('adds and takes off several tags from one open list', async () => {
    const { tag: picker, view } = await openForm(new CategoriesApi())
    await picker.click()
    expect(picker.keys()).toEqual([ids.aswan, ids.eid, ids.work])
    await picker.press('ArrowDown')
    await picker.press('ArrowDown')
    await picker.press('Enter')
    await picker.pick(ids.work)
    expect(tags.value).toEqual([{ id: ids.eid, name: 'Eid' }, { id: ids.work, name: 'Work' }])
    expect(picker.isOpen()).toBe(true)
    expect(picker.options().map((item) => item.attributes('aria-selected'))).toEqual(['false', 'true', 'true'])
    await picker.pick(ids.work)
    expect(tags.value.map((tag) => tag.id)).toEqual([ids.eid])
    const chosen = view.get('tags-chosen').get('button')
    expect(chosen.attributes('aria-label')).toBe('Remove Eid')
    await chosen.trigger('click')
    expect(tags.value).toEqual([])
    expect(sent).not.toHaveBeenCalled()
  })

  it('takes off the last one with Backspace in the empty field only', async () => {
    tags.value = [{ id: ids.eid, name: 'Eid' }, { id: ids.work, name: 'Work' }]
    const { tag: picker } = await openForm(new CategoriesApi())
    await picker.type('a')
    await picker.press('Backspace')
    expect(tags.value).toHaveLength(2)
    await picker.leave()
    await picker.press('Backspace')
    expect(tags.value.map((tag) => tag.id)).toEqual([ids.eid])
  })

  it('searches the API and creates a tag that is not there', async () => {
    const api = new CategoriesApi()
    const { tag: picker } = await openForm(api)
    await picker.click()
    // The same name to the API: nothing to add.
    await picker.type('EID')
    await searched(api, 'EID')
    expect(picker.keys()).toEqual([ids.eid])
    await picker.type(' Ramadan ')
    expect(picker.input().attributes('aria-activedescendant')).toBeUndefined()
    await searched(api, 'Ramadan')
    expect(picker.keys()).toEqual(['new'])
    expect(picker.options()[0]!.text()).toBe('Add "Ramadan"')
    await picker.press('Enter')
    expect(api.calls('POST', '/tags')[0]?.body).toEqual({ name: 'Ramadan' })
    expect(tags.value.map((tag) => tag.name)).toEqual(['Ramadan'])
    expect(picker.value()).toBe('')
    expect(sent).not.toHaveBeenCalled()
  })

  it('shows why a new tag was refused, and keeps the text', async () => {
    const api = new CategoriesApi().on('POST', '/tags', fail(422, 'validation_failed', { fields: { name: ['There is a tag with this name already.'] } }))
    const { tag: picker } = await openForm(api)
    await picker.click()
    await picker.type('Ramadan')
    await searched(api, 'Ramadan')
    await picker.press('Enter')
    expect(picker.list().text()).toContain('There is a tag with this name already.')
    expect(picker.value()).toBe('Ramadan')
    expect(tags.value).toEqual([])
  })

  it('offers no new tag to who may not add one, and says when nothing matches', async () => {
    const api = viewer()
    const { tag: picker } = await openForm(api)
    await picker.click()
    await picker.type('zzz')
    await searched(api, 'zzz')
    expect(picker.keys()).toEqual([])
    expect(picker.list().text()).toContain('Nothing matches "zzz".')
  })

  it('says when there are more than it shows, and when the search failed', async () => {
    const api = new CategoriesApi().on('GET', '/tags', ok({ data: data.tags, meta: { next_cursor: 'c-2' } }))
    const { tag: picker } = await openForm(api)
    await picker.click()
    expect(picker.list().text()).toContain('There are more.')
    await picker.press('Escape')
    api.on('GET', '/tags', fail(500, 'server_error'))
    await picker.click()
    await nextTick()
    expect(picker.list().get('[role="alert"]').text()).not.toBe('')
    expect(picker.keys()).toEqual([])
  })
})
