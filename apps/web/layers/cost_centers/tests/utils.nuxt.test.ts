import { describe, expect, it } from 'vitest'
import { assetReminderIcon, hasFuelParts, nearerOf, readFuelLitres, readWholeNumber } from '#imports'

describe('what is typed', () => {
  it.each([['90,750', 90_750], ['٩٠٧٥٠', 90_750], ['0', 0], ['90750.5', null], ['-4', null], ['about 90', null], ['10000001', null], ['', null]])('%s as whole kilometres', (typed, value) => expect(readWholeNumber(typed, 0, 9_999_999)).toBe(value))
  it.each([['42', '42'], ['41.50', '41.5'], ['٤١٫٢٥', '41.25'], ['41.255', null], ['0', null], ['0.5', '0.5'], ['1234567', null], ['full', null]])('%s as litres', (typed, value) => expect(readFuelLitres(typed)).toBe(value))
})

describe('what comes first', () => {
  it('compares a distance with a day, as the API does', () => {
    expect(nearerOf({ days_left: 50, distance_left: 1_250 })).toEqual({ by: 'distance', left: 1_250, isSoon: true })
    expect(nearerOf({ days_left: 10, distance_left: 1_250 })).toEqual({ by: 'days', left: 10, isSoon: true })
    expect(nearerOf({ days_left: 50, distance_left: null })).toEqual({ by: 'days', left: 50, isSoon: false })
    expect(nearerOf({ days_left: null, distance_left: null })).toBeNull()
  })
})

it('shows fuel for cars, and for anything that has some', () => {
  expect(hasFuelParts({ type: 'vehicle', odometer: null })).toBe(true)
  expect(hasFuelParts({ type: 'property', odometer: null })).toBe(false)
  expect(hasFuelParts({ type: 'equipment', odometer: { value: 1, logged_on: '2026-12-01' } })).toBe(true)
  expect(hasFuelParts({ type: 'equipment', odometer: null }, [{}])).toBe(true)
})

it.each([['Oil change', 'droplet'], ['تغيير الزيت', 'droplet'], ['Boiler', 'wrench'], ['Licence renewal', 'id-card'], ['تجديد الرخصة', 'id-card'], ['Insurance', 'shield-check'], ['Tyres', 'wrench']])('has a picture for %s', (title, icon) => expect(assetReminderIcon(title)).toBe(icon))
