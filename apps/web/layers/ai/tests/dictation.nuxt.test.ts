import { mountSuspended } from '@nuxt/test-utils/runtime'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ClaudeBox } from '#components'

// Speaking into the box, with a browser whose speech recognition does what the test says.
class Recognition {
  static last: Recognition
  lang = ''
  interimResults = false
  onresult: ((event: unknown) => void) | null = null
  onerror: ((event: unknown) => void) | null = null
  onend: (() => void) | null = null
  start = vi.fn()
  stop = vi.fn()
  abort = vi.fn()
  constructor() {
    Recognition.last = this
  }

  hear(...parts: string[]): void {
    this.onresult?.({ results: parts.map((transcript) => [{ transcript }]) })
  }
}

let box: Awaited<ReturnType<typeof mountSuspended>> | undefined
async function mountBox(locale: 'ar' | 'en' = 'en', modelValue = '') {
  const wrapper = await mountSuspended(ClaudeBox, { props: { placeholder: 'Write', modelValue, 'onUpdate:modelValue': (value: string) => wrapper.setProps({ modelValue: value }) }, route: locale === 'en' ? '/en' : '/', attachTo: document.body })
  box = wrapper
  const find = (testId: string) => wrapper.find(`[data-testid="${testId}"]`)
  return { wrapper, find, tap: (testId: string) => find(testId).trigger('click'), text: () => (find('claude-text').element as HTMLTextAreaElement).value }
}

beforeEach(() => {
  window.localStorage.clear()
  vi.stubGlobal('webkitSpeechRecognition', Recognition)
})
afterEach(() => {
  box?.unmount()
  vi.unstubAllGlobals()
})

describe('speaking', () => {
  it('is not offered where the browser cannot do it', async () => {
    vi.unstubAllGlobals()
    expect((await mountBox()).find('claude-voice').exists()).toBe(false)
  })

  it('says once who may hear it, before the microphone opens', async () => {
    const first = await mountBox('ar')
    await first.tap('claude-voice')
    expect(first.find('claude-voice-note').text()).toContain('على خوادمها')
    expect(first.find('claude-listening').exists()).toBe(false)
    await first.tap('claude-voice-agree')
    expect(Recognition.last.start).toHaveBeenCalledOnce()
    expect(Recognition.last.lang).toBe('ar-EG')
    first.wrapper.unmount()
    expect(Recognition.last.abort).toHaveBeenCalledOnce()

    const next = await mountBox('en')
    await next.tap('claude-voice')
    expect(next.find('claude-voice-note').exists()).toBe(false)
    expect(Recognition.last.lang).toBe('en-US')
  })

  it('writes the words behind what is there, and sends nothing by itself', async () => {
    window.localStorage.setItem('claude:voice-told', '1')
    const view = await mountBox('en', 'Yesterday')
    await view.tap('claude-voice')
    expect(view.find('claude-listening').exists()).toBe(true)
    Recognition.last.hear('I paid')
    Recognition.last.hear('I paid 500', 'for internet')
    await view.wrapper.vm.$nextTick()
    expect(view.text()).toBe('Yesterday I paid 500 for internet')
    await view.tap('claude-voice')
    expect(Recognition.last.stop).toHaveBeenCalledOnce()
    Recognition.last.onend?.()
    await view.wrapper.vm.$nextTick()
    expect(view.find('claude-listening').exists()).toBe(false)
    expect(view.find('claude-voice-problem').exists()).toBe(false)
    expect(view.wrapper.emitted('send')).toBeUndefined()
  })

  it('does not write over what is corrected by hand, nor into the next message', async () => {
    window.localStorage.setItem('claude:voice-told', '1')
    const view = await mountBox()
    await view.tap('claude-voice')
    Recognition.last.hear('I paid 50')
    await view.wrapper.vm.$nextTick()
    await view.find('claude-text').setValue('I paid 500')
    Recognition.last.hear('I paid 50 for')
    await view.wrapper.vm.$nextTick()
    expect(view.text()).toBe('I paid 500')

    await view.tap('claude-voice')
    Recognition.last.hear('for internet')
    await view.wrapper.vm.$nextTick()
    await view.find('claude-box').trigger('submit')
    expect(view.wrapper.emitted('send')).toEqual([['I paid 500 for internet', null]])
    expect(Recognition.last.abort).toHaveBeenCalledOnce()
  })

  it.each([
    ['not-allowed', 'Allow it for this site'],
    ['no-speech', 'Nothing was heard'],
    ['network', 'does not work in this browser'],
  ])('explains %s', async (error, words) => {
    window.localStorage.setItem('claude:voice-told', '1')
    const view = await mountBox()
    await view.tap('claude-voice')
    Recognition.last.onerror?.({ error })
    Recognition.last.onend?.()
    await view.wrapper.vm.$nextTick()
    expect(view.find('claude-voice-problem').text()).toContain(words)
  })
})
