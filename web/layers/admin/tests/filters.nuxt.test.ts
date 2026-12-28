import { mountSuspended } from '@nuxt/test-utils/runtime'
import { describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick, ref, useRouter } from '#imports'
import { settle } from '../../../tests/support/nuxt'
import AdminSearch from '../app/components/AdminSearch.vue'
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

describe('AdminSearch', () => {
  it('keeps a letter typed while its own search is on the way to the address', async () => {
    const value = ref('')
    let pass: () => void = () => {}
    const Parent = defineComponent({
      // The address answers late, as the router does.
      setup: () => () => h(AdminSearch, { label: 'Search', modelValue: value.value, 'onUpdate:modelValue': (next: string | undefined) => (pass = () => (value.value = next ?? '')) }),
    })
    const view = await mountSuspended(Parent)
    const input = view.get('input')
    await input.setValue('sar')
    await view.get('form').trigger('submit')
    await input.setValue('sara')
    pass()
    await nextTick()
    await nextTick()
    expect(input.element.value).toBe('sara')

    // A change from outside still arrives.
    value.value = ''
    await nextTick()
    await nextTick()
    expect(input.element.value).toBe('')
  })
})
