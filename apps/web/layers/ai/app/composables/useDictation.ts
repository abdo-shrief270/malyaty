// The browser's own speech recognition, of which TypeScript knows nothing.
interface Recognition {
  lang: string
  interimResults: boolean
  onresult: ((event: { results: ArrayLike<ArrayLike<{ transcript: string }>> }) => void) | null
  onerror: ((event: { error: string }) => void) | null
  onend: (() => void) | null
  start: () => void
  stop: () => void
  abort: () => void
}
type SpeechWindow = { SpeechRecognition?: new () => Recognition; webkitSpeechRecognition?: new () => Recognition }

const TOLD = 'claude:voice-told'

/**
 * Speaking instead of typing. The browser turns the speech into text, with its maker's servers in many browsers, and
 * `onWords` gets all that was understood so far, again and again until the speaker pauses. Neither our API nor Claude ever
 * gets the sound. Before the microphone opens for the first time on this device, `isTelling` asks to say so.
 */
export function useDictation(onWords: (words: string) => void) {
  const { locale } = useI18n()
  const { SpeechRecognition, webkitSpeechRecognition } = (import.meta.client ? window : {}) as SpeechWindow
  const Recognizer = SpeechRecognition ?? webkitSpeechRecognition

  const isTelling = ref(false)
  const isListening = ref(false)
  const problem = ref<'refused' | 'silent' | 'failed' | null>(null)
  let current: Recognition | null = null

  function wasTold(): boolean {
    try {
      return window.localStorage.getItem(TOLD) !== null
    } catch {
      return false
    }
  }

  /** For a tap on the microphone. */
  function toggle(): void {
    // What was said until now still comes.
    if (current) return current.stop()
    problem.value = null
    if (wasTold()) listen()
    else isTelling.value = !isTelling.value
  }

  /** The note was read. */
  function agree(): void {
    try {
      window.localStorage.setItem(TOLD, '1')
    } catch {
      // A browser that keeps nothing tells it again the next time.
    }
    isTelling.value = false
    listen()
  }

  function listen(): void {
    if (!Recognizer || current) return
    const recognition = new Recognizer()
    let hasWords = false
    recognition.lang = locale.value === 'ar' ? 'ar-EG' : 'en-US'
    recognition.interimResults = true
    recognition.onresult = ({ results }) => {
      if (current !== recognition) return
      const words = Array.from(results, (result) => result[0]?.transcript.trim() ?? '').filter(Boolean).join(' ')
      if (!words) return
      hasWords = true
      onWords(words)
    }
    recognition.onerror = ({ error }) => {
      if (current !== recognition || error === 'no-speech' || error === 'aborted') return
      problem.value = error === 'not-allowed' || error === 'audio-capture' ? 'refused' : 'failed'
    }
    recognition.onend = () => {
      if (current !== recognition) return
      current = null
      isListening.value = false
      if (!hasWords) problem.value ??= 'silent'
    }
    current = recognition
    isListening.value = true
    try {
      recognition.start()
    } catch {
      cancel()
      problem.value = 'failed'
    }
  }

  /** Closes the microphone; what comes after this is not wanted any more. */
  function cancel(): void {
    const recognition = current
    current = null
    isListening.value = false
    isTelling.value = false
    problem.value = null
    recognition?.abort()
  }
  onRelease(cancel)

  return { isSupported: !!Recognizer, isTelling, isListening, problem, toggle, agree, cancel }
}
