import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/operations'

describe('operations fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['SystemReport', [data.healthy, data.broken]],
    ['FailedTask', [...data.tasks, data.unknown, data.answer]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
