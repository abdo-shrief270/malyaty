import type { AssetLog, AssetReminder, CostCenter, CostCenterType } from '../types/cost-centers'

// Cars and other things with running costs: what is typed about them, and what stands beside them.

export const costCenterTypes = ['vehicle', 'property', 'equipment', 'general'] as const satisfies readonly CostCenterType[]
export const costCenterIcon = (type: CostCenterType): string => (({ vehicle: 'car', property: 'home', equipment: 'laptop', general: 'package' }) as const)[type]

/** The limits of the contract. */
export const MAX_ODOMETER = 9_999_999
export const MAX_REPEAT_DISTANCE = 1_000_000

/** A whole number as people type it, `90,750` or `٩٠٧٥٠`. Null when it is none, or out of these bounds. */
export function readWholeNumber(text: string, least: number, most: number): number | null {
  const typed = readNumber(text)
  if (!typed || typed.negative || /[1-9]/.test(typed.fraction) || typed.fraction.length > 2 || typed.whole.length > 9) return null
  const value = Number(typed.whole)
  return value >= least && value <= most ? value : null
}

/** Litres as the API takes them, with at most two decimals: `41.5`. Null when what is typed is none. */
export function readFuelLitres(text: string): string | null {
  const typed = readNumber(text)
  if (!typed || typed.negative) return null
  const fraction = typed.fraction.replace(/0+$/, '')
  if (fraction.length > 2 || typed.whole.length > 6 || (typed.whole === '0' && !fraction)) return null
  return fraction ? `${typed.whole}.${fraction}` : typed.whole
}

/** Fuel and distance are for cars. Anything else shows them only when somebody wrote some down for it. */
export const hasFuelParts = (one: Pick<CostCenter, 'type' | 'odometer'>, logs: readonly unknown[] = []): boolean => one.type === 'vehicle' || one.odometer !== null || logs.length > 0

/** The rest of its expense was for something else. */
export const isPartOfExpense = ({ expense }: Pick<AssetLog, 'expense'>): boolean => expense !== null && expense.amount.amount !== expense.total.amount

/** The API compares a distance with a day as if so much were driven a day. */
const KM_PER_DAY = 40
/** How long before its day something is marked. */
const SOON_DAYS = 32

/** What of a reminder comes first: its day or its distance. Null when neither says how far off it is. */
export function nearerOf({ days_left: days, distance_left: distance }: Pick<AssetReminder, 'days_left' | 'distance_left'>): { by: 'days' | 'distance'; left: number; isSoon: boolean } | null {
  const inDays = distance === null ? Infinity : distance / KM_PER_DAY
  if (distance !== null && (days === null || inDays < days)) return { by: 'distance', left: distance, isSoon: inDays <= SOON_DAYS }
  return days === null ? null : { by: 'days', left: days, isSoon: days <= SOON_DAYS }
}

const reminderIcons: [RegExp, string][] = [
  [/\boil\b|زيت/i, 'droplet'],
  [/licen[cs]e|registration|رخصة|ترخيص/i, 'id-card'],
  [/insurance|تأمين/i, 'shield-check'],
]
/** A picture for the usual ones, by their title; a tool for everything else. */
export const assetReminderIcon = (title: string): string => reminderIcons.find(([words]) => words.test(title))?.[1] ?? 'wrench'

/** The log an odometer does not fit to, from the `422` of the API. */
export function odometerNeighbour(cause: unknown): { logged_on: string; odometer: number } | null {
  const found = isApiError(cause) ? (cause.details.neighbour as { logged_on?: unknown; odometer?: unknown } | undefined) : undefined
  return typeof found?.logged_on === 'string' && typeof found.odometer === 'number' ? { logged_on: found.logged_on, odometer: found.odometer } : null
}
