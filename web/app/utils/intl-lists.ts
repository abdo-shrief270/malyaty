import { currentTimezone } from './timezones'

// Choices for currency, timezone and country fields. The codes are fixed lists of what is current and what the API
// accepts (`currency_unknown`, `country_unknown`, `timezone:all`): browsers also name retired codes, each under the
// name of its successor. The names come from the browser, in the language of the page.
// tests/unit/intl-lists.test.ts compares them with a list taken from the API.

// ISO 3166-1 alpha-2, the officially assigned codes.
const countries = `
  AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ
  CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO
  FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE
  JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO
  MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW
  PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM
  TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW
`

// ISO 4217, money people are paid in: without fund codes, metals and test codes, and without currencies that were
// replaced (BGN, HRK, ZWL...). XCG and ZWG are missing because the API does not know them yet.
const currencies = `
  AED AFN ALL AMD AOA ARS AUD AWG AZN BAM BBD BDT BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP CNY
  COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR
  ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK
  MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF
  SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX USD UYU
  UZS VED VES VND VUV WST XAF XCD XOF XPF YER ZAR ZMW
`

const codes = (list: string): string[] => list.trim().split(/\s+/)

export interface Choice {
  value: string
  label: string
}

function byLabel(locale: string): (a: Choice, b: Choice) => number {
  const collator = new Intl.Collator(locale)
  return (a, b) => collator.compare(a.label, b.label)
}

/** ISO 4217 codes with their names: "EGP · Egyptian Pound". Sorted by code. */
export function currencyChoices(locale: string): Choice[] {
  const names = new Intl.DisplayNames([locale], { type: 'currency', fallback: 'none' })
  return codes(currencies).map((code) => {
    const name = names.of(code)
    return { value: code, label: name ? `${code} · ${name}` : code }
  })
}

/** IANA timezone names, each place once and under its current name. */
export function timezoneChoices(): Choice[] {
  let zones: string[] = []
  try {
    zones = Intl.supportedValuesOf('timeZone')
  } catch {
    // An old browser: the select still has UTC and the saved value.
  }
  const current = new Set(['UTC', ...zones].map(currentTimezone).filter((zone) => zone !== null))
  return [...current].sort().map((zone) => ({ value: zone, label: zone.replaceAll('_', ' ') }))
}

/** ISO 3166-1 alpha-2 codes with their names, sorted by name. */
export function countryChoices(locale: string): Choice[] {
  const names = new Intl.DisplayNames([locale], { type: 'region' })
  return codes(countries)
    .map((code) => ({ value: code, label: names.of(code) ?? code }))
    .sort(byLabel(locale))
}

/** Adds the current value when the list does not have it, so a select never shows a blank for saved data. */
export function withCurrent(choices: Choice[], current: string | null | undefined): Choice[] {
  if (!current || choices.some((choice) => choice.value === current)) return choices
  return [{ value: current, label: current }, ...choices]
}
