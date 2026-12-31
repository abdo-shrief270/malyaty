import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/feedback'

describe('feedback fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['AdminFeedbackDetail', data.messages],
    ['FeedbackIdea', data.ideas],
    ['FeedbackItem', data.mine],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
