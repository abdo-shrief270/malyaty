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

  it('has the key of the first one again when it is sent after another', () => {
    const once = createOnceKey()
    const first = once.keyFor({ title: 'Dinner' })
    const second = once.keyFor({ title: 'Lunch' })
    expect(once.keyFor({ title: 'Dinner' })).toBe(first)
    once.renew({ title: 'Dinner' })
    expect(once.keyFor({ title: 'Dinner' })).not.toBe(first)
    expect(once.keyFor({ title: 'Lunch' })).toBe(second)
  })
})
