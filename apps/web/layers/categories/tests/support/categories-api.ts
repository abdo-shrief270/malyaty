import type { Category, Tag } from '#layers/categories/app/types/categories'
import * as shell from '../../../../tests/fixtures/data'
import { FakeApi, fail, noContent, ok, type FakeHandler } from '../../../../tests/support/fake-api'
import * as data from '../fixtures/categories'

// The routes of /packages/contracts/openapi/categories.yaml over a list in memory: enough of the rules for the screens (a
// child follows its parent into the archive, a group is ordered as a whole), refusals only where a test asks for them.
export class CategoriesApi extends FakeApi {
  categories: Category[]
  tags: Tag[] = data.tags
  private added = 100

  constructor(keys: string[] = data.allKeys, categories: Category[] = data.categories) {
    super()
    this.categories = categories
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      this.capabilities[workspace] = { ...before, permissions: [...before.permissions, ...keys] }
    }
    const one = (answer: (category: Category, body: Record<string, unknown>) => unknown): FakeHandler => ({ body }, [id]) => {
      const category = this.categories.find((item) => item.id === id)
      return category ? ok({ data: answer(category, body ?? {}) }) : fail(404, 'not_found')
    }
    this.on('GET', '/categories', () => ok({ data: this.categories }))
    this.on('POST', '/categories', ({ body }) => {
      const parent = this.categories.find((item) => item.id === body?.parent_id)
      const created = { ...data.categories[0]!, parent_id: null, icon: null, color: null, budget_group: parent?.budget_group ?? null, ...body, id: this.nextId(), sort: 99 } as Category
      this.categories = [...this.categories, created]
      return { status: 201, body: { data: created } }
    })
    this.on('POST', '/categories/reorder', ({ body }) => {
      const order = body?.ids as string[]
      this.categories = this.categories.map((item) => (order.includes(item.id) ? { ...item, sort: order.indexOf(item.id) + 1 } : item))
      return ok({ data: this.categories.filter((item) => order.includes(item.id)) })
    })
    this.on('PATCH', '/categories/*', one((category, body) => {
      this.categories = this.categories.map((item) =>
        item.id === category.id ? { ...item, ...body } : body.is_archived === true && item.parent_id === category.id ? { ...item, is_archived: true } : item,
      )
      return this.categories.find((item) => item.id === category.id)
    }))
    this.on('DELETE', '/categories/*', (_request, [id]) => {
      this.categories = this.categories.filter((item) => item.id !== id)
      return noContent()
    })
    this.on('GET', '/tags', ({ query }) => {
      const name = (query.get('filter[name]') ?? '').toLowerCase()
      return ok({ data: this.tags.filter((item) => item.name.toLowerCase().includes(name)), meta: { next_cursor: null } })
    })
    this.on('POST', '/tags', ({ body }) => {
      const created: Tag = { ...data.tags[0]!, id: this.nextId(), name: String(body?.name) }
      this.tags = [...this.tags, created]
      return { status: 201, body: { data: created } }
    })
    this.on('PATCH', '/tags/*', ({ body }, [id]) => {
      this.tags = this.tags.map((item) => (item.id === id ? { ...item, name: String(body?.name) } : item))
      return ok({ data: this.tags.find((item) => item.id === id) })
    })
    this.on('DELETE', '/tags/*', (_request, [id]) => {
      this.tags = this.tags.filter((item) => item.id !== id)
      return noContent()
    })
  }

  private nextId(): string {
    this.added += 1
    return `01jnew${String(this.added).padStart(20, '0')}`
  }
}

/** A member who may only look: the API answers `can` with nothing. */
export function viewer(): CategoriesApi {
  const none = { update: false, archive: false, delete: false }
  const api = new CategoriesApi(['categories.view'], data.categories.map((item) => ({ ...item, can: none })))
  api.tags = data.tags.map((item) => ({ ...item, can: { update: false, delete: false } }))
  return api
}
