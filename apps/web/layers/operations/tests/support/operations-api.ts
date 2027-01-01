import type { FailedTask, SystemReport } from '#layers/operations/app/types/operations'
import { fail, noContent, ok } from '../../../../tests/support/fake-api'
import * as admin from '../../../admin/tests/fixtures/admin'
import { AdminApi } from '../../../admin/tests/support/admin-api'
import * as data from '../fixtures/operations'

const PATH = '/admin/system/failed-tasks'

/** The panel's side of /packages/contracts/openapi/operations.yaml. */
export class OperationsApi extends AdminApi {
  report: SystemReport
  tasks: FailedTask[] = data.tasks
  /** How many "Try all again" takes. */
  takes = 200

  constructor(report: SystemReport = data.healthy) {
    super()
    this.report = report
    this.read('/admin/session', () => ok({ data: { ...admin.session, sections: [...new Set([...admin.session.sections, 'announcements', 'system'])] } }))
    this.read('/admin/system', () => ok({ data: this.report }))
    this.read(PATH, () => ok({ data: this.tasks, meta: { next_cursor: null, total: this.tasks.length } }))
    const takeOut = (id: string | undefined) => {
      if (!this.tasks.some((task) => task.id === id)) return fail(404, 'not_found')
      this.setTasks(this.tasks.filter((task) => task.id !== id))
      return noContent()
    }
    this.write('POST', `${PATH}/*/retry`, (_request, [id]) => (this.tasks.find((task) => task.id === id)?.can_retry === false ? fail(409, 'task_not_retryable') : takeOut(id)))
    this.write('DELETE', `${PATH}/*`, (_request, [id]) => takeOut(id))
    this.write('POST', `${PATH}/retry`, () => {
      const able = this.tasks.filter((task) => task.can_retry)
      const taken = able.slice(0, this.takes)
      const skipped = this.tasks.length - able.length
      this.setTasks(this.tasks.filter((task) => !taken.includes(task)))
      return ok({ data: { retried: taken.length, left: able.length - taken.length, skipped } })
    })
  }

  setTasks(tasks: FailedTask[]): void {
    this.tasks = tasks
    this.report = { ...this.report, failed: { count: tasks.length, oldest_at: tasks.at(-1)?.failed_at ?? null } }
  }
}
