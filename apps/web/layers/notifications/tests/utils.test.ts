import { beforeAll, describe, expect, it, vi } from 'vitest'
import { intlLocale } from '../../../app/utils/format'
import { todayIn } from '../../currency/app/utils/exchange-rates'
import { hourOfDay, keyText, noticeDays, targetPath, withChange } from '../app/utils/notifications'
import { preferences } from './fixtures/notifications'

// Auto-imported in the app.
beforeAll(() => {
  vi.stubGlobal('intlLocale', intlLocale)
  vi.stubGlobal('todayIn', todayIn)
})

const id = '01jnote0000000000000000001'

describe('targetPath', () => {
  it.each([
    ['scheduled_item', '/app/scheduled/'],
    ['due', '/app/dues/'],
    ['invoice', '/app/invoices/'],
    ['transaction', '/app/transactions/'],
    ['account', '/app/accounts/'],
    ['contact', '/app/contacts/'],
    ['project', '/app/projects/'],
  ])('%s opens its page', (kind, path) => expect(targetPath({ kind, id })).toBe(path + id))

  it('knows nothing else', () => {
    expect(targetPath(null)).toBeNull()
    for (const kind of ['budget', '', 'toString', '__proto__']) expect(targetPath({ kind, id }), kind).toBeNull()
    for (const wrong of ['', '../settings', 'https://evil.example', `${id}/edit`]) expect(targetPath({ kind: 'due', id: wrong }), wrong).toBeNull()
  })
})

describe('noticeDays', () => {
  // 00:30 of the 22nd in Cairo, still the 21st in UTC.
  const now = new Date('2026-12-21T22:30:00Z')
  it('goes by the day of the workspace', () => {
    const days = noticeDays('Africa/Cairo', 'en', now)
    expect(days.isToday('2026-12-21T22:05:00Z')).toBe(true)
    expect(days.isToday('2026-12-21T21:55:00Z')).toBe(false)
    expect(noticeDays('UTC', 'en', now).isToday('2026-12-21T21:55:00Z')).toBe(true)
  })

  it('says the time, yesterday, the day, and the year when it is another one', () => {
    const label = (iso: string, language = 'en') => noticeDays('Africa/Cairo', language, now).label(iso, 'Yesterday')
    expect(label('2026-12-21T22:05:00Z')).toBe('00:05')
    expect(label('2026-12-21T07:00:00Z')).toBe('Yesterday')
    expect(label('2026-12-18T07:00:00Z')).toBe('18 Dec')
    expect(label('2025-12-30T07:00:00Z')).toBe('30 Dec 2025')
    expect(label('2026-12-18T07:00:00Z', 'ar')).toBe('18 ديسمبر')
  })
})

it('says what part of the day an hour is', () => {
  expect(['09:00', '12:30', '16:00', '21:00', '24:00'].map(hourOfDay)).toEqual([
    { time: '9:00', part: 'morning' },
    { time: '12:30', part: 'afternoon' },
    { time: '4:00', part: 'afternoon' },
    { time: '9:00', part: 'evening' },
    { time: '12:00', part: 'morning' },
  ])
})

it('puts a change over what there was, and leaves the rest', () => {
  const before = preferences()
  const after = withChange(withChange(before, { groups: [{ key: 'dues', email: true }] }), { digests: { monthly: true } })
  expect(after.groups.find(({ key }) => key === 'dues')).toMatchObject({ push: true, email: true })
  expect(after.digests).toEqual({ weekly: true, monthly: true })
  expect({ ...after, groups: after.groups.filter(({ key }) => key !== 'dues'), digests: before.digests }).toEqual({ ...before, groups: before.groups.filter(({ key }) => key !== 'dues') })
})

it('writes the key of a subscription as the API does', () => {
  expect(keyText(new Uint8Array([251, 255, 190, 1]).buffer)).toBe('-_--AQ')
  expect(keyText(null)).toBe('')
})
