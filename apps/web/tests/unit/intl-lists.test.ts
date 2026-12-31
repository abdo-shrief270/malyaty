import { afterEach, describe, expect, it, vi } from 'vitest'
import { countryChoices, currencyChoices, timezoneChoices, withCurrent } from '../../app/utils/intl-lists'
import { browserTimezone, currentTimezone } from '../../app/utils/timezones'
import accepted from '../fixtures/api-codes.json'

// What the selects offer, against what the API accepts. The fixture was taken from PHP, with
// `timezone_identifiers_list()` and Kernel/Support/IsoCodes for every two- and three-letter code.
const api = { timezones: new Set(accepted.timezones.split(' ')), countries: new Set(accepted.countries.split(' ')), currencies: new Set(accepted.currencies.split(' ')) }
const values = (choices: { value: string }[]) => choices.map((choice) => choice.value)
const refused = (choices: { value: string }[], known: Set<string>) => values(choices).filter((value) => !known.has(value))

afterEach(() => vi.restoreAllMocks())

describe('timezones', () => {
  it.each([
    ['Asia/Calcutta', 'Asia/Kolkata'],
    ['Europe/Kiev', 'Europe/Kyiv'],
    ['Asia/Katmandu', 'Asia/Kathmandu'],
    ['Asia/Saigon', 'Asia/Ho_Chi_Minh'],
    ['America/Buenos_Aires', 'America/Argentina/Buenos_Aires'],
    ['Africa/Cairo', 'Africa/Cairo'],
    ['Etc/UTC', 'UTC'],
  ])('%s is %s now', (old, current) => {
    expect(currentTimezone(old)).toBe(current)
    expect(api.timezones.has(current)).toBe(true)
  })

  it('has no name for what the API does not take', () => {
    expect(['Etc/GMT+3', 'EST', 'US/Eastern', 'Factory'].map(currentTimezone)).toEqual([null, null, null, null])
  })

  it('offers only accepted names, each once, and leaves out no place of this browser', () => {
    const offered = values(timezoneChoices())
    expect(refused(timezoneChoices(), api.timezones)).toEqual([])
    expect(new Set(offered).size).toBe(offered.length)
    expect([...api.timezones].filter((zone) => !offered.includes(zone))).toEqual([])
  })

  it('does the same in a browser that lists other names', () => {
    vi.spyOn(Intl, 'supportedValuesOf').mockReturnValue(['Etc/GMT+3', 'CET', 'US/Eastern', 'Asia/Kolkata', 'Asia/Calcutta', 'Australia/Canberra'])
    expect(values(timezoneChoices())).toEqual(['Asia/Kolkata', 'Australia/Sydney', 'UTC'])
  })

  it('reads the timezone of the browser under its current name', () => {
    const zone = (timeZone: string) => vi.spyOn(Intl, 'DateTimeFormat').mockReturnValue({ resolvedOptions: () => ({ timeZone }) } as Intl.DateTimeFormat)
    zone('Asia/Calcutta')
    expect(browserTimezone()).toBe('Asia/Kolkata')
    zone('Etc/GMT-3')
    expect(browserTimezone()).toBeUndefined()
  })
})

describe('countries and currencies', () => {
  it('offers current countries the API accepts, each name once', () => {
    const choices = countryChoices('en')
    expect(refused(choices, api.countries)).toEqual([])
    expect(choices).toHaveLength(249)
    expect(new Set(choices.map((choice) => choice.label)).size).toBe(249)
    // Retired codes, exceptional reservations, and codes that are no country.
    for (const code of ['YD', 'DD', 'SU', 'FX', 'UK', 'AN', 'YU', 'EU', 'UN', 'XA', 'IC']) expect(values(choices)).not.toContain(code)
    expect(countryChoices('ar').find((choice) => choice.value === 'EG')?.label).toBe('مصر')
  })

  it('offers current currencies the API accepts, with their names', () => {
    const choices = currencyChoices('en')
    expect(refused(choices, api.currencies)).toEqual([])
    for (const code of ['EGP', 'SAR', 'AED', 'KWD', 'USD', 'EUR']) expect(values(choices)).toContain(code)
    for (const code of ['HRK', 'BGN', 'ZWL', 'SLL', 'CUC', 'XSU', 'XDR', 'XAU']) expect(values(choices)).not.toContain(code)
    expect(choices.find((choice) => choice.value === 'EGP')?.label).toBe('EGP · Egyptian Pound')
  })

  it('still shows a saved value that is not offered', () => {
    expect(withCurrent([{ value: 'EG', label: 'Egypt' }], 'XK')[0]).toEqual({ value: 'XK', label: 'XK' })
  })
})
