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
  const matches = (category: Category): boolean => nameMatches(category.name, query)
  return nodes.flatMap((node) => {
    const self = matches(node.category)
    const children = node.children.filter((child) => child.is_archived === archived && (self || matches(child)))
    return children.length || (self && node.category.is_archived === archived) ? [{ category: node.category, children }] : []
  })
}
