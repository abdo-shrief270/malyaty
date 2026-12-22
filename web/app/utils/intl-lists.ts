// Choices for currency, timezone and country fields, from the browser's own data: no list to keep in step, and the
// names come in the language of the page. The API has the last word (`currency_unknown`, `country_unknown`).

export interface Choice {
  value: string
  label: string
}

function supported(key: 'currency' | 'timeZone'): string[] {
  try {
    return Intl.supportedValuesOf(key)
  } catch {
    return []
  }
}

function byLabel(locale: string): (a: Choice, b: Choice) => number {
  const collator = new Intl.Collator(locale)
  return (a, b) => collator.compare(a.label, b.label)
}

/** ISO 4217 codes with their names: "EGP · Egyptian Pound". Sorted by code. */
export function currencyChoices(locale: string): Choice[] {
  const names = new Intl.DisplayNames([locale], { type: 'currency', fallback: 'none' })
  return supported('currency').map((code) => {
    const name = names.of(code)
    return { value: code, label: name ? `${code} · ${name}` : code }
  })
}

/** IANA timezone names. */
export function timezoneChoices(): Choice[] {
  return supported('timeZone').map((zone) => ({ value: zone, label: zone.replaceAll('_', ' ') }))
}

// Two-letter region codes that are not countries (unions, test and private-use codes).
const notCountries = new Set(['EU', 'EZ', 'UN', 'ZZ', 'XA', 'XB', 'QO'])

/** ISO 3166-1 alpha-2 codes with their names, sorted by name. */
export function countryChoices(locale: string): Choice[] {
  const names = new Intl.DisplayNames([locale], { type: 'region', fallback: 'none' })
  const letters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'
  const choices: Choice[] = []
  for (const a of letters) {
    for (const b of letters) {
      const code = a + b
      if (notCountries.has(code)) continue
      let name: string | undefined
      try {
        name = names.of(code)
      } catch {
        name = undefined
      }
      if (name && name !== code) choices.push({ value: code, label: name })
    }
  }
  return choices.sort(byLabel(locale))
}

/** Adds the current value when the list does not have it, so a select never shows a blank for saved data. */
export function withCurrent(choices: Choice[], current: string | null | undefined): Choice[] {
  if (!current || choices.some((choice) => choice.value === current)) return choices
  return [{ value: current, label: current }, ...choices]
}
