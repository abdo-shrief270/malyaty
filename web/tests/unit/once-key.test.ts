import { describe, expect, it } from 'vitest'
import { createOnceKey } from '../../app/utils/once-key'

describe('createOnceKey', () => {
  it('keeps the key while the same thing is sent, and only then', () => {
    const once = createOnceKey()
    const first = once.keyFor({ title: 'Dinner' })
    expect(first).toMatch(/^[0-9a-f]{32}$/)
    expect(once.keyFor({ title: 'Dinner' })).toBe(first)
    const corrected = once.keyFor({ title: 'Lunch' })
    expect(corrected).not.toBe(first)
    once.renew()
    expect(once.keyFor({ title: 'Lunch' })).not.toBe(corrected)
  })
})
