import { describe, expect, it } from 'vitest'
import { hoursOf, lineAmount, quantityText, readQuantity, sumOfAmounts } from '../app/utils/invoice-amounts'
import { invoiceChanges, invoiceDraftOf, invoiceInput, isBlankLine, newInvoiceLine, readNextNumber, tidyLines } from '../app/utils/invoices'
import * as data from './fixtures/invoices'

const today = '2026-12-22'

describe('what a line comes to', () => {
  it.each([['1', 100], ['2.5', 250], ['12.50', 1250], ['٢٫٥', 250], ['0.01', 1]])('reads %s as %i hundredths', (text, hundredths) => {
    expect(readQuantity(text)).toBe(hundredths)
  })
  it.each(['', '0', '-1', '1.234', 'x', '10000000000'])('refuses "%s"', (text) => {
    expect(readQuantity(text)).toBeNull()
  })
  it('writes quantities as the API does', () => {
    expect([100, 250, 1205].map(quantityText)).toEqual(['1', '2.50', '12.05'])
  })
  it('makes hours of minutes in whole numbers', () => {
    expect([60, 50, 20, 390, 1].map(hoursOf)).toEqual([100, 83, 33, 650, 2])
  })
  it('rounds half a unit up, without floats', () => {
    expect(lineAmount(50, 1)).toBe(1)
    expect(lineAmount(49, 1)).toBe(0)
    expect(lineAmount(83, 40_001)).toBe(33_201)
    expect(lineAmount(100, 999_999_999_999_999)).toBe(999_999_999_999_999)
    expect(lineAmount(101, 999_999_999_999_999)).toBeNull()
  })
  it('adds up, or says that it is too much', () => {
    expect(sumOfAmounts([1, 2, 3])).toBe(6)
    expect(sumOfAmounts([999_999_999_999_999, 1])).toBeNull()
  })
})

describe('what is sent', () => {
  const [draft, sent] = [data.invoices[0]!, data.invoices[1]!]
  it('leaves days that nobody chose to the API', () => {
    const form = invoiceDraftOf(draft, data.settings, today)
    expect([form.issued_on, form.due_on]).toEqual([today, '2027-01-05'])
    expect(invoiceInput(form, data.settings, today)).toMatchObject({ issued_on: null, due_on: null, contact_id: draft.contact.id, currency: 'EGP' })
    expect(invoiceInput({ ...form, due_on: '2027-02-01' }, data.settings, today)).toMatchObject({ issued_on: null, due_on: '2027-02-01' })
  })
  it('names the project alone, the time without a quantity and the stage', () => {
    const input = invoiceInput(invoiceDraftOf(sent, data.settings, today), data.settings, today, sent)
    expect(input).not.toHaveProperty('contact_id')
    expect(input).not.toHaveProperty('currency')
    expect(input.items[0]).toHaveProperty('milestone_id')
    expect(input.items[1]).not.toHaveProperty('quantity')
  })
  it('is only what differs, with the lines when the project does', () => {
    const before = invoiceInput(invoiceDraftOf(draft, data.settings, today), data.settings, today)
    expect(invoiceChanges(before, before)).toEqual({})
    expect(Object.keys(invoiceChanges({ ...before, notes: 'x' }, before))).toEqual(['notes'])
    expect(Object.keys(invoiceChanges({ ...before, project_id: 'p' }, before)).sort()).toEqual(['discount', 'items', 'project_id'])
    expect(invoiceChanges({ ...before, currency: 'USD' }, before)).toMatchObject({ currency: 'USD', discount: null, items: before.items })
  })
  it('knows a line nobody wrote in', () => {
    expect(isBlankLine(newInvoiceLine())).toBe(true)
    expect(isBlankLine(newInvoiceLine({ price: 0 }))).toBe(false)
    expect(tidyLines(' One \r\n\n two ')).toBe('One\ntwo')
  })
})

describe('the next number', () => {
  it.each([['INV-0013', 'INV-', 13, 4], ['7', '', 7, 1], ['2026/09', '2026/', 9, 2], ['A12345678901', 'A12', 345678901, 9]])('%s', (text, prefix, next, digits) => {
    expect(readNextNumber(text)).toEqual({ prefix, next_number: next, digits })
  })
  it.each(['', 'INV-', 'INV-000', 'an invoice number of mine 1'])('refuses "%s"', (text) => {
    expect(readNextNumber(text)).toBeNull()
  })
})
