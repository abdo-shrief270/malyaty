import type { Category, CategoryKind } from '../types/categories'

/** A main category with the ones inside it, both in their order. */
export interface CategoryNode {
  category: Category
  children: Category[]
}

const bySort = (a: Category, b: Category): number => a.sort - b.sort || (a.id < b.id ? -1 : 1)

/** The two levels of one kind, from the flat list of the API. */
export function categoryTree(categories: Category[], kind: CategoryKind): CategoryNode[] {
  const children = new Map<string, Category[]>()
  for (const category of categories) {
    if (category.parent_id) children.set(category.parent_id, [...(children.get(category.parent_id) ?? []), category])
  }
  return categories
    .filter((category) => category.kind === kind && category.parent_id === null)
    .sort(bySort)
    .map((category) => ({ category, children: (children.get(category.id) ?? []).sort(bySort) }))
}

/** Every category of the group this one is ordered in: the ones inside its parent, or the main ones of its kind. */
export function categoryGroup(categories: Category[], { parent_id, kind }: Category): Category[] {
  return categories.filter((category) => category.parent_id === parent_id && category.kind === kind).sort(bySort)
}

export interface CategoryFilter {
  /** The archived ones, or the ones in use for new entries. */
  archived: boolean
  query?: string
}

/**
 * What to show of the tree. A main category that does not fit itself stays as the heading of the ones inside it that
 * do; when its own name matches the search, everything inside it is shown.
 */
export function filterTree(nodes: CategoryNode[], { archived, query = '' }: CategoryFilter): CategoryNode[] {
  const wanted = searchKey(query)
  const matches = (category: Category): boolean => !wanted || searchKey(category.name).includes(wanted)
  return nodes.flatMap((node) => {
    const self = matches(node.category)
    const children = node.children.filter((child) => child.is_archived === archived && (self || matches(child)))
    return children.length || (self && node.category.is_archived === archived) ? [{ category: node.category, children }] : []
  })
}

/**
 * Moves one category up (-1) or down (1) past its neighbour on screen. `group` is the whole group in its order,
 * which the API wants back complete; `shown` are the ids on screen, so what is hidden (archived) is passed over.
 * Null when there is no neighbour on that side.
 */
export function movedOrder(group: string[], shown: string[], id: string, step: -1 | 1): string[] | null {
  const visible = group.filter((item) => shown.includes(item))
  const at = visible.indexOf(id)
  const neighbour = visible[at + step]
  if (at === -1 || neighbour === undefined) return null
  const rest = group.filter((item) => item !== id)
  rest.splice(rest.indexOf(neighbour) + (step === 1 ? 1 : 0), 0, id)
  return rest
}
