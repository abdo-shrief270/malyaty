import { mountSuspended } from '@nuxt/test-utils/runtime'
import { describe, expect, it } from 'vitest'
import { defineComponent, h, useRouter } from '#imports'
import { settle } from '../../../tests/support/nuxt'
import { oneOf, useQueryFilters } from '../app/composables/useQueryFilters'

describe('useQueryFilters', () => {
  it('keeps filters chosen while the address is still changing, and lets the last word win', async () => {
    let query!: ReturnType<typeof useQueryFilters<'a' | 'b'>>
    await mountSuspended(defineComponent({ setup: () => ((query = useQueryFilters(['a', 'b'] as const)), () => h('div')) }), { route: '/?other=1' })
    query.filters.a = '1'
    await Promise.resolve()
    query.filters.b = '2'
    await settle()
    expect(useRouter().currentRoute.value.query).toEqual({ other: '1', a: '1', b: '2' })
    expect(query.active.value).toBe(true)

    query.filters.a = '3'
    query.reset()
    await settle()
    expect(useRouter().currentRoute.value.query).toEqual({ other: '1' })
    expect(query.active.value).toBe(false)
  })

  it('drops a value that is not allowed', () => {
    expect(oneOf('yes', ['true', 'false'])).toBeUndefined()
    expect(oneOf('true', ['true', 'false'])).toBe('true')
  })
})
