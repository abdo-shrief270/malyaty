import type { InjectionKey, Ref } from 'vue'

interface WidgetPlace {
  /** Whether the card has something to say, as far as it knows now. */
  says: (something: boolean) => void
  /** The page has a hero, so a card with nothing to say is not to be loud about it. */
  isCalm: Readonly<Ref<boolean>>
}
const key: InjectionKey<WidgetPlace> = Symbol('widget-place')

/** The widgets that had nothing to say when the home page was last open, so that the next time they are at its end at once. */
export const useQuietWidgets = () => useState<string[]>('home:quiet-widgets', () => [])

/** For <HomeWidget>: what is inside it can say whether it has something to say. */
export const provideWidgetPlace = (place: WidgetPlace): void => provide(key, place)

/** For the base components: null everywhere but in a card of the home page. */
export const useWidgetPlace = (): WidgetPlace | null => inject(key, null)
