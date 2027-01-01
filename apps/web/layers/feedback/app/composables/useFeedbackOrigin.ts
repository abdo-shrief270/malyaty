const PAGE = '/app/settings/feedback'

const useOrigin = () => useState<string | null>('feedback:origin', () => null)

/** The page of the app somebody was on before they came to tell us something, by its name. Null after a full page load. */
export const useFeedbackOrigin = (): Readonly<Ref<string | null>> => readonly(useOrigin())

/** Keeps it, for the layer's plugin: `afterEach` of the router and what empties it. */
export function useFeedbackOriginKeeper() {
  const origin = useOrigin()

  return {
    note(to: string, from: string): void {
      const [here, before] = [barePath(to), barePath(from)]
      // /app/settings leads on to its first page by itself: neither is where somebody was.
      if (here === PAGE || here === '/app/settings' || before === '/app/settings') return
      if (here === '/app' || here.startsWith('/app/')) origin.value = appPageName(here)
    },
    forget: () => (origin.value = null),
  }
}
