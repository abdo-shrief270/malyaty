import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/categories'

// The fixtures of this layer's tests follow /packages/contracts/openapi/categories.yaml.
describe('category fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['Category', [...data.categories, ...data.uncounted]],
    ['Tag', data.tags],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('Category', { ...data.categories[0], note: 'x' })).not.toEqual([])
  })
})
