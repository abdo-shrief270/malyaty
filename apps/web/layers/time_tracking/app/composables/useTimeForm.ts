import type { Ref } from 'vue'
import type { Project } from '#layers/projects/app/types/projects'
import type { TimeDraft } from '../utils/time'

type TimeField = 'project' | 'day' | 'hours' | 'minutes' | 'note'
const inApi: Record<TimeField, string[]> = { project: ['project_id'], day: ['worked_on'], hours: [], minutes: ['minutes'], note: ['note'] }

/** What the two forms about time have in common: what is wrong, and where the focus goes then. */
export function useTimeForm(draft: TimeDraft, form: ReturnType<typeof useFormSubmit>, element: Ref<HTMLElement | null>) {
  const { t } = useI18n()
  const { today } = useExchangeRates()

  const checked = ref(false)
  const dayIncomplete = ref(false)
  watch(() => draft.day, () => (dayIncomplete.value = false))

  const problems = computed<Partial<Record<TimeField, string>>>(() => {
    const { problem } = readDuration(draft.hours, draft.minutes)
    const isDay = !dayIncomplete.value && isDueDay(draft.day)
    return {
      ...(draft.project ? {} : { project: t('time.form.missing.project') }),
      ...(isDay ? (draft.day > today.value ? { day: t('time.form.missing.ahead') } : {}) : { day: t('transactions.form.missing.day') }),
      ...(problem ? { [problem === 'minutes' ? 'minutes' : 'hours']: t(`time.form.missing.${problem}`) } : {}),
    }
  })
  const problemOf = (field: TimeField): string | undefined => (checked.value ? problems.value[field] : undefined) ?? inApi[field].map((name) => form.fieldError(name)).find(Boolean)
  const otherError = computed(() => {
    const names = Object.keys(form.fieldErrors.value)
    const odd = names.find((name) => !Object.values(inApi).flat().includes(name))
    return odd ? form.fieldError(odd) : names.length ? null : form.error.value
  })

  async function toFirstError(): Promise<void> {
    await nextTick()
    const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
    if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"], input'))?.focus()
  }

  /** Whether it can be sent. Says why not, and goes there. */
  function check(): boolean {
    checked.value = true
    dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="day"]')?.validity?.badInput ?? false
    if (!Object.keys(problems.value).length) return true
    void toFirstError()
    return false
  }
  function clear(): void {
    checked.value = dayIncomplete.value = false
    form.clear()
  }

  /** Hours of a fixed price are not paid for one by one, unless the project has a price for them. */
  function follow(project: Project | null): void {
    if (project) draft.billable = project.billing_type === 'hourly' || !!project.hourly_rate
  }

  return { problemOf, otherError, check, clear, toFirstError, follow }
}
