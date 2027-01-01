import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/announcements'

describe('announcement fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['Announcement', [data.current, data.plain]],
    ['AdminAnnouncement', data.announcements],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
