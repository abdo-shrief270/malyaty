import type { ApiData, Money } from '~/types/api'
import type { Milestone, ProjectWithMilestones } from '#layers/projects/app/types/projects'
import type { TimeEntry } from '#layers/time_tracking/app/types/time'
import type { InvoiceDraftLine } from '../utils/invoices'
import type { InvoiceWithItems } from '../types/invoicing'

/**
 * The work of a project that can go on an invoice: stages nobody was asked to pay by another invoice, and hours the client pays
 * for. What the saved draft has already counts too, so that a line can be taken off and put back before it is saved.
 *
 *   lines   what is on the form now; it is not offered twice
 */
export function useProjectWork(lines: () => readonly InvoiceDraftLine[], invoice: () => InvoiceWithItems | null) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const { unbilled } = useTimeTotals()

  const project = shallowRef<ProjectWithMilestones | null>(null)
  /** Null while they are not known. */
  const entries = shallowRef<TimeEntry[] | null>(null)
  const pending = ref(false)
  const error = shallowRef<unknown>(null)
  let latest = 0

  const seesTime = computed(() => can('time_tracking.view'))
  const seesProject = computed(() => can('projects.view'))
  /** Only who may change the project may ask the client for a stage of it. */
  const mayAddStage = computed(() => seesProject.value && project.value?.can.update !== false)

  /** The time on the draft as it is saved: asked for page by page until all of it is found. */
  async function timeOnDraft(id: string): Promise<TimeEntry[]> {
    const wanted = new Set(invoice()?.project?.id === id ? invoice()!.items.flatMap((item) => item.time_entry_ids) : [])
    const found: TimeEntry[] = []
    let cursor: string | null = null
    while (found.length < wanted.size) {
      const page: { data: TimeEntry[]; meta: { next_cursor: string | null } } = await api.get('/time-entries', { query: { cursor, limit: 100, filter: { project_id: id, billable: 'true', invoiced: 'true' } } })
      found.push(...page.data.filter((entry) => wanted.has(entry.id)))
      cursor = page.meta.next_cursor
      if (!cursor) break
    }
    return found
  }

  async function load(id: string | null): Promise<void> {
    const call = ++latest
    if (project.value?.id !== id) project.value = entries.value = null
    error.value = null
    pending.value = !!id
    if (!id) return
    try {
      const [found, open, own] = await Promise.all([
        seesProject.value ? api.get<ApiData<ProjectWithMilestones>>(`/projects/${id}`) : null,
        seesTime.value ? unbilled({ project_id: id }) : [],
        seesTime.value ? timeOnDraft(id) : [],
      ])
      if (call !== latest) return
      project.value = found?.data ?? null
      entries.value = [...new Map([...open, ...own].map((entry) => [entry.id, entry])).values()].sort((a, b) => b.worked_on.localeCompare(a.worked_on))
    } catch (cause) {
      if (call === latest) error.value = cause
    } finally {
      if (call === latest) pending.value = false
    }
  }

  const open = computed<Milestone[]>(
    () => project.value?.milestones.filter((stage) => (stage.invoice ? stage.invoice.id === invoice()?.id : ['planned', 'due'].includes(stage.status) && !stage.paid.amount)) ?? [],
  )
  const stages = computed(() => {
    const used = new Set(lines().map((line) => line.milestone))
    return open.value.filter((stage) => !used.has(stage.id))
  })
  const hours = computed(() => {
    const used = new Set(lines().flatMap((line) => line.time))
    return entries.value?.filter((entry) => !used.has(entry.id)) ?? []
  })
  const readyMinutes = computed(() => hours.value.reduce((sum, entry) => sum + entry.minutes, 0))
  /** At the price of an hour of the project. */
  const readyWorth = computed<Money | null>(() => {
    const rate = project.value?.hourly_rate
    const amount = rate && lineAmount(hoursOf(readyMinutes.value), rate.amount)
    return rate && amount ? { amount, currency: rate.currency } : null
  })

  /** What a line is about went on another invoice meanwhile, as far as the last answers say. */
  function isTaken(line: InvoiceDraftLine): boolean {
    if (line.milestone) return !!project.value && !open.value.some((stage) => stage.id === line.milestone)
    if (!line.time.length || !entries.value) return false
    const free = new Set(entries.value.map((entry) => entry.id))
    return !line.time.every((id) => free.has(id))
  }

  return { project, pending, error, load, stages, hours, readyMinutes, readyWorth, isTaken, seesTime, seesProject, mayAddStage }
}
