import type { Branch, BranchFlow, BranchInput } from '#layers/branches/app/types/branches'
import type { Department, DepartmentInput } from '#layers/departments/app/types/departments'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeHandler, type FakeRequest, type FakeResponse } from '../../../../tests/support/fake-api'
import { TransactionsApi, everyKey as otherKeys } from '../../../transactions/tests/support/transactions-api'
import * as data from '../fixtures/branches'

export const everyKey = [...otherKeys, ...data.branchKeys, ...data.departmentKeys]

/** The routes of /packages/contracts/openapi/branches.yaml and departments.yaml over lists in memory: enough of the rules for the screens. */
export class BranchesApi extends TransactionsApi {
  branches: Branch[] = [data.maadi, data.nasr]
  flows: Record<string, BranchFlow> = data.flows
  withoutBranch = data.flowOf(0, 0)
  /** Each followed by its parts. */
  departments: Department[] = [data.sales, data.marketing, data.warehouse, data.office]
  spent: Record<string, number> = data.spent
  spentWithout = 0
  private madeHere = 500

  constructor(keys: string[] = everyKey) {
    super(keys)
    const [hasBranches, hasDepartments] = [keys.includes('branches.view'), keys.includes('departments.view')]
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      this.capabilities[workspace] = {
        ...before,
        nav: [...before.nav, ...(hasBranches ? [{ key: 'branches', route: '/app/branches', icon: 'store' }] : []), ...(hasDepartments ? [{ key: 'departments', route: '/app/departments', icon: 'network' }] : [])],
        fields: { ...before.fields, 'transaction.branch': hasBranches, 'transaction.department': hasDepartments },
      }
    }

    const shown = <T extends { is_archived: boolean }>(all: T[], { query }: FakeRequest): FakeResponse => {
      const wanted = query.get('filter[is_archived]')
      return ok({ data: all.filter((one) => !wanted || String(one.is_archived) === wanted) })
    }
    const periodOf = ({ query }: FakeRequest) => ({ from: query.get('from') ?? '2026-12-01', to: query.get('to') ?? '2026-12-31' })
    type Body = Record<string, unknown>

    this.on('GET', '/branches', (request) => shown(this.branches, request))
    this.on('POST', '/branches', ({ body }) => {
      const input = body as unknown as BranchInput
      const taken = this.codeTaken(input)
      if (taken) return taken
      const made = data.branch(this.ownId(), input.name, { code: input.code })
      this.branches = [...this.branches, made]
      return { status: 201, body: { data: made } }
    })
    this.on('GET', '/branches/summary', (request) =>
      ok({ data: { period: periodOf(request), branches: this.branches.filter((one) => !one.is_archived).map((one) => ({ branch: one, flow: this.flows[one.id] ?? data.flowOf(0, 0) })), without: this.withoutBranch } }))
    const aBranch = (answer: (found: Branch, body: Body) => FakeResponse): FakeHandler => ({ body }, [id]) => {
      const found = this.branches.find((one) => one.id === id)
      return found ? answer(found, body ?? {}) : fail(404, 'not_found')
    }
    const putBranch = (now: Branch): FakeResponse => {
      this.branches = this.branches.map((one) => (one.id === now.id ? now : one))
      return ok({ data: now })
    }
    this.on('PATCH', '/branches/*', aBranch((found, body) => this.codeTaken(body as Partial<BranchInput>, found.id) ?? putBranch({ ...found, ...body })))
    this.on('PUT', '/branches/*/accounts', aBranch((found, body) => {
      const wanted = body.account_ids as string[]
      this.branches = this.branches.map((one) => ({ ...one, accounts: one.accounts.filter(({ id }) => !wanted.includes(id)) }))
      return putBranch({ ...found, accounts: this.accounts.filter(({ id }) => wanted.includes(id)).map(({ id, name, is_archived }) => ({ id, name, is_archived })) })
    }))
    this.on('DELETE', '/branches/*', aBranch((found) => {
      if (found.accounts.length || this.transactions.some((one) => one.branch_id === found.id)) return fail(409, 'branch_in_use', {}, 'Something belongs to this branch.')
      this.branches = this.branches.filter((one) => one !== found)
      return noContent()
    }))

    this.on('GET', '/departments', (request) => shown(this.departments, request))
    this.on('POST', '/departments', ({ body }) => {
      const { name, parent_id: parent } = body as unknown as DepartmentInput
      const made = data.department(this.ownId(), name, { parent_id: parent })
      this.placeDepartment(made)
      return { status: 201, body: { data: made } }
    })
    this.on('GET', '/departments/summary', (request) => ok({ data: { period: periodOf(request), ...this.spending() } }))
    const aDepartment = (answer: (found: Department, body: Body) => FakeResponse): FakeHandler => ({ body }, [id]) => {
      const found = this.departments.find((one) => one.id === id)
      return found ? answer(found, body ?? {}) : fail(404, 'not_found')
    }
    this.on('PATCH', '/departments/*', aDepartment((found, body) => {
      const now = { ...found, ...body } as Department
      if (body.is_archived === false && this.departments.find((one) => one.id === found.parent_id)?.is_archived) return fail(409, 'department_parent_archived', {}, 'Bring the department above it back first.')
      if (body.is_archived) this.departments = this.departments.map((one) => (one.parent_id === found.id ? { ...one, is_archived: true } : one))
      this.placeDepartment(now)
      return ok({ data: now })
    }))
    this.on('DELETE', '/departments/*', aDepartment((found) => {
      if (this.departments.some((one) => one.parent_id === found.id)) return fail(409, 'department_has_children', {}, 'This department has parts. Move or delete them first.')
      if (this.spent[found.id]) return fail(409, 'department_in_use', {}, 'Something belongs to this department.')
      this.departments = this.departments.filter((one) => one !== found)
      return noContent()
    }))
  }

  private codeTaken({ code }: Partial<BranchInput>, own?: string): FakeResponse | null {
    return code && this.branches.some((one) => one.id !== own && one.code === code) ? fail(422, 'validation_failed', { fields: { code: ['Another branch has this code already.'] } }) : null
  }

  private placeDepartment(now: Department): void {
    const all = this.departments.some((one) => one.id === now.id) ? this.departments.map((one) => (one.id === now.id ? now : one)) : [...this.departments, now]
    this.departments = all.filter((one) => !one.parent_id).flatMap((one) => [one, ...all.filter((part) => part.parent_id === one.id)])
  }

  private spending() {
    const own = (one: Department): number => this.spent[one.id] ?? 0
    const rows = this.departments.filter((one) => !one.is_archived || own(one)).map((one) => ({ department: one, own_amount: data.egp(own(one)), amount: data.egp(this.departments.filter((part) => part.parent_id === one.id).reduce((sum, part) => sum + own(part), own(one))) }))
    const largestFirst = (some: typeof rows) => [...some].sort((a, b) => b.amount.amount - a.amount.amount)
    const departments = largestFirst(rows.filter(({ department }) => !department.parent_id)).flatMap((row) => [row, ...largestFirst(rows.filter(({ department }) => department.parent_id === row.department.id))])
    return { departments, without: data.egp(this.spentWithout), total: data.egp(rows.reduce((sum, row) => sum + row.own_amount.amount, this.spentWithout)) }
  }

  private ownId(): string {
    this.madeHere += 1
    return `01jbra${String(this.madeHere).padStart(20, '0')}`
  }
}

/** Somebody who may only look. */
export function branchesViewer(): BranchesApi {
  const api = new BranchesApi(['branches.view', 'departments.view', 'transactions.view', 'accounts.view', 'categories.view'])
  const can = { update: false, delete: false }
  api.branches = [...api.branches, data.oldShop].map((one) => ({ ...one, can }))
  api.departments = [...api.departments, data.closed].map((one) => ({ ...one, can: { ...can, archive: false } }))
  return api
}
