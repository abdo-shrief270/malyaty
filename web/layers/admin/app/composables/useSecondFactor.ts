// One question at a time, whoever asks: two requests that need the code share the dialog and its answer.
let question: Promise<boolean> | null = null
let answerQuestion: ((proved: boolean) => void) | null = null

/**
 * The second factor of the panel. Every request that changes something may answer `403 two_factor_required` (none
 * proved in the last 15 minutes). confirmed() then asks for a code in <AdminSecondFactorDialog />, which the layout
 * renders once and which proves it with POST /auth/2fa/challenge, and sends the request once more.
 *
 * Closing the dialog leaves everything as it was: the caller gets the error `second_factor_cancelled`. So does
 * leaving the page that asked: a change nobody is looking at any more must not run when a code is typed later.
 * Screens use it through useAdminAction().
 */
export function useSecondFactor() {
  const open = useState('admin:second-factor', () => false)
  /** What the code is for, in words, for the dialog. */
  const about = useState<string | null>('admin:second-factor-about', () => null)

  function ask(what?: string): Promise<boolean> {
    about.value = what ?? null
    open.value = true
    question ??= new Promise<boolean>((resolve) => {
      answerQuestion = resolve
    })
    return question
  }

  /** Closes the dialog with an answer: the factor was proved, or the admin changed their mind. */
  function settle(proved: boolean): void {
    open.value = false
    answerQuestion?.(proved)
    question = null
    answerQuestion = null
  }

  async function confirmed<T>(request: () => Promise<T>, what?: string): Promise<T> {
    try {
      return await request()
    } catch (error) {
      if (!isApiError(error) || error.code !== 'two_factor_required') throw error
    }
    if (!(await ask(what))) throw new ApiError(0, 'second_factor_cancelled', '')
    return request()
  }

  return { open, about, confirmed, settle }
}
