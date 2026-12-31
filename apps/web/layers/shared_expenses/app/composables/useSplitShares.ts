import type { ContactSummary } from '#layers/contacts/app/types/contacts'
import type { Money } from '~/types/api'
import type { ShareDue, ShareInput, SharedExpense, SplitMethod } from '../types/splits'

export interface SplitPerson {
  key: number
  /** Null for whoever paid. */
  contact: ContactSummary | null
  amount: number | null
  /** What is typed is no amount. */
  invalid: boolean
  percent: string
  /** What they owe already, of a split that is changed. */
  due: ShareDue | null
}

/** Sums that may be more than a number holds. */
const sumOf = (amounts: number[]): bigint => amounts.reduce((sum, amount) => sum + BigInt(amount), 0n)
const asNumber = (amount: bigint): number | null => (amount >= 0n && amount <= BigInt(Number.MAX_SAFE_INTEGER) ? Number(amount) : null)

/**
 * Who shares a cost, and what each part comes to while it is typed. The own part is what the others leave, so the parts
 * always add up; split equally, it is a part like the others.
 */
export function useSplitShares(total: () => number | null, split: SharedExpense | null) {
  const { t } = useI18n()
  let keys = 0
  const person = (contact: ContactSummary | null, more: Partial<SplitPerson> = {}): SplitPerson => ({ key: keys++, contact, amount: null, invalid: false, percent: '', due: null, ...more })

  const method = ref<SplitMethod>(split?.split_method ?? 'equal')
  // In the order of the API: which part gets what is left over depends on it.
  const known = split?.shares.map(({ contact, amount, percent, due }) => person(contact, { amount: amount.amount, percent: percent ? percentText(readPercentHundredths(percent) ?? 0) : '', due })) ?? []
  /** Whoever paid takes a part when it is split equally: a split from elsewhere may be without. */
  const withMe = ref(!split || known.some(({ contact }) => !contact))
  const people = ref<SplitPerson[]>(known.some(({ contact }) => !contact) ? known : [person(null), ...known])
  const others = computed(() => people.value.filter(({ contact }) => contact))

  const percentOf = ({ percent }: SplitPerson): number | null => readPercentHundredths(percent)
  const takenPercent = computed(() => others.value.reduce((sum, one) => sum + (percentOf(one) ?? 0), 0))
  const takenAmount = computed(() => sumOf(others.value.map(({ amount }) => Math.max(0, amount ?? 0))))
  const isOver = computed(() => (method.value === 'percent' ? takenPercent.value > WHOLE_PERCENT : method.value === 'exact' && total() !== null && takenAmount.value > BigInt(total()!)))

  const weights = computed(() => people.value.map((one) => (method.value === 'equal' ? (one.contact || withMe.value ? 1 : 0) : one.contact ? (percentOf(one) ?? 0) : Math.max(0, WHOLE_PERCENT - takenPercent.value))))
  /** What each of them pays, in the order of `people`; null while that cannot be said. */
  const parts = computed<(number | null)[]>(() => {
    const all = total()
    if (all === null || all <= 0) return people.value.map(() => null)
    if (method.value !== 'exact') return isOver.value ? people.value.map(() => null) : divideAmount(all, weights.value)
    return people.value.map(({ contact, amount }) => (contact ? amount : asNumber(BigInt(all) - takenAmount.value)))
  })
  const partOf = (one: SplitPerson): number | null => parts.value[people.value.indexOf(one)] ?? null
  const ownPart = computed(() => partOf(people.value.find(({ contact }) => !contact)!))
  const othersPart = computed(() => (ownPart.value === null ? null : total()! - ownPart.value))

  /** Another way to split starts with what stood there before. */
  function setMethod(now: SplitMethod): void {
    if (now === method.value) return
    const [amounts, shares] = [parts.value, divideAmount(WHOLE_PERCENT, method.value === 'exact' ? parts.value.map((part) => part ?? 0) : weights.value)]
    const isBlank = others.value.every((one) => (now === 'exact' ? one.amount === null && !one.invalid : !one.percent.trim()))
    if (isBlank) {
      people.value.forEach((one, at) => {
        if (!one.contact) return
        if (now === 'exact') one.amount = amounts[at] || null
        else if (now === 'percent') one.percent = shares[at] ? percentText(shares[at]!) : ''
      })
    }
    method.value = now
    if (now !== 'equal') withMe.value = true
  }

  const add = (contact: ContactSummary): SplitPerson => {
    const added = person(contact)
    people.value.push(added)
    return added
  }
  const remove = ({ key }: SplitPerson): void => void (people.value = people.value.filter((one) => one.key !== key))
  const has = (id: string): boolean => people.value.some(({ contact }) => contact?.id === id)

  function problemOf(one: SplitPerson): string | null {
    if (!one.contact) return null
    if (method.value === 'exact') {
      if (one.invalid) return t('currency.money.number')
      if (one.amount === null) return t('splits.form.missing.part')
    }
    if (method.value === 'percent' && percentOf(one) === null) return t(one.percent.trim() ? 'splits.form.missing.percent' : 'splits.form.missing.part')
    return !isOver.value && partOf(one) === 0 ? t('splits.form.missing.zero') : null
  }

  // --- what the API gets ------------------------------------------------------------------------------------------------
  const sent = computed(() => people.value.filter(({ contact }) => contact || method.value !== 'equal' || withMe.value))
  const input = (currency: Money['currency']): ShareInput[] =>
    sent.value.map((one) => {
      const contact_id = one.contact?.id ?? null
      if (method.value === 'exact') return { contact_id, amount: { amount: partOf(one) ?? 0, currency } }
      return method.value === 'percent' ? { contact_id, percent: percentText(weights.value[people.value.indexOf(one)]!) } : { contact_id }
    })
  /** The name by which the API speaks of one of them. */
  const fieldOf = ({ key }: SplitPerson): string => `shares.${sent.value.findIndex((one) => one.key === key)}`

  const state = (): string => JSON.stringify([method.value, withMe.value, people.value.map(({ contact, amount, percent, invalid }) => [contact?.id, method.value === 'exact' && contact ? [amount, invalid] : null, method.value === 'percent' ? percent : null])])
  const start = state()
  const isChanged = computed(() => state() !== start)

  return { method, people, others, withMe, isOver, takenAmount, partOf, ownPart, othersPart, setMethod, add, remove, has, problemOf, input, fieldOf, isChanged }
}
export type SplitShares = ReturnType<typeof useSplitShares>
