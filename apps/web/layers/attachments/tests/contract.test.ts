import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/attachments'

// The fixtures of this layer's tests follow /packages/contracts/openapi/attachments.yaml.
describe('attachment fixtures follow the contract', () => {
  it('Attachment', () => {
    for (const value of data.attachments) expect(errorsOf('Attachment', value)).toEqual([])
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('Attachment', { ...data.attachments[0], note: 'x' })).not.toEqual([])
  })
})
