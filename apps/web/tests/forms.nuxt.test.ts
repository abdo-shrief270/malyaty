import { mountSuspended } from '@nuxt/test-utils/runtime'
import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref, type Ref } from 'vue'
import { useRecord, useStillHere, useToasts, useUnsavedGuard, useWorkspaces } from '#imports'
import UnsavedQuestion from '~/components/UnsavedQuestion.vue'
import { ApiError } from '~/utils/api-client'
import * as data from './fixtures/data'
import { FakeApi } from './support/fake-api'
import { isolateTests, open, settle } from './support/nuxt'

// What every form and page of a record uses. That a page asks before it is left, and where the focus goes, is tested
// with the pages that do it (layers/accounts, layers/contacts).
isolateTests()

/** Runs a composable in a component, which can go away. */
async function inSetup<T>(use: () => T): Promise<{ result: T; leave: () => void }> {
  let result!: T
  const wrapper = await mountSuspended(defineComponent({ setup: () => ((result = use()), () => h('i')) }))
  return { result, leave: () => wrapper.unmount() }
}

describe('useUnsavedGuard', () => {
  const form = async (dirty: Ref<boolean>) => {
    let guard!: ReturnType<typeof useUnsavedGuard>
    const wrapper = await mountSuspended(
      defineComponent({
        setup: () => {
          guard = useUnsavedGuard(() => dirty.value)
          return () => h(UnsavedQuestion, { guard })
        },
      }),
    )
    const answer = async (testId: string) => {
      await wrapper.get(`[data-testid="${testId}"]`).trigger('click')
      await settle()
    }
    return { wrapper, guard, answer }
  }

  it('asks only when something is typed, and does what the person says', async () => {
    const dirty = ref(false)
    const { wrapper, guard, answer } = await form(dirty)
    const done: string[] = []
    await guard.attempt(() => done.push('nothing typed'))
    expect(done).toEqual(['nothing typed'])

    dirty.value = true
    void guard.attempt(() => done.push('stayed'))
    await settle()
    expect(wrapper.get('dialog').attributes('open')).toBeDefined()
    await answer('cancel')
    expect(wrapper.get('dialog').attributes('open')).toBeUndefined()
    void guard.attempt(() => done.push('left'))
    await answer('confirm')
    expect(done).toEqual(['nothing typed', 'left'])
  })

  it('takes Escape as "stay", and asks again even when the browser is late to say it closed the first question', async () => {
    const { wrapper, guard } = await form(ref(true))
    void guard.attempt(() => undefined)
    await settle()
    await wrapper.get('dialog').trigger('cancel')
    expect(guard.asking.value).toBe(false)
    void guard.attempt(() => undefined)
    await wrapper.get('dialog').trigger('close')
    await settle()
    expect(guard.asking.value).toBe(true)
  })

  it('says what became of the text when the form goes away under it, and nothing when there was none', async () => {
    const { toasts } = useToasts()
    ;(await form(ref(false))).wrapper.unmount()
    expect(toasts.value).toEqual([])
    ;(await form(ref(true))).wrapper.unmount()
    expect(toasts.value).toHaveLength(1)
  })
})

describe('useRecord', () => {
  it('keeps what is on screen while it asks again, and says when no answer came', async () => {
    let answer: () => Promise<string> = async () => 'first'
    const { result: record } = await inSetup(() => useRecord(() => answer()))
    await settle()
    expect(record.data.value).toBe('first')
    answer = () => Promise.reject(new ApiError(503, 'service_unavailable', ''))
    await record.refresh()
    expect([record.data.value, record.stale.value]).toEqual(['first', true])
    answer = async () => 'second'
    await record.refresh()
    expect([record.data.value, record.stale.value]).toEqual(['second', false])
    answer = () => Promise.reject(new ApiError(404, 'not_found', ''))
    await record.refresh()
    expect(record.data.value).toBeNull()
    expect(record.error.value).toMatchObject({ status: 404 })
  })

  it('does not put an answer of before over a change', async () => {
    let release: (value: string) => void = () => undefined
    let asked = 0
    const { result: record } = await inSetup(() => useRecord(() => (++asked === 2 ? new Promise<string>((resolve) => (release = resolve)) : Promise.resolve(`answer ${asked}`))))
    await settle()
    const refreshing = record.refresh()
    record.set('changed')
    release('old')
    await refreshing
    expect(record.data.value).toBe('answer 3')
  })
})

describe('useStillHere', () => {
  it('knows when the page or the workspace is another one', async () => {
    const view = await open('/en/app', new FakeApi())
    expect(view.find('page-title').exists()).toBe(true)
    const left = await inSetup(useStillHere)
    expect(left.result()).toBe(true)
    left.leave()
    expect(left.result()).toBe(false)
    const moved = await inSetup(useStillHere)
    await useWorkspaces().open(data.ids.shop)
    expect(moved.result()).toBe(false)
  })
})
