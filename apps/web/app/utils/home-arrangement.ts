import type { UiPrefs } from '~/types/api'
import { movedOrder } from './moved-order'
import type { WidgetLooks } from './registries'

// The order of the widgets on the home page in the member's preferences (`dashboard_layout`, PUT /me/ui-prefs). It can name
// widgets this app cannot draw: they keep their place and stay as hidden as they were.

export interface ArrangedWidget {
  key: string
  hidden: boolean
}

type Layout = UiPrefs['dashboard_layout']

/** Every key there is, in order. The API puts what the order does not name after the rest; where hidden ones go it does not say. */
function everyKey(layout: Layout, shown: string[]): string[] {
  return [...new Set([...layout.order, ...shown, ...layout.hidden])]
}

/** What can be arranged here: the widgets on the home page (`shown`, from the capabilities) and the hidden ones. */
export function arrangedWidgets(layout: Layout, shown: string[], canDraw: (key: string) => boolean): ArrangedWidget[] {
  return everyKey(layout, shown)
    .filter((key) => canDraw(key) && (shown.includes(key) || layout.hidden.includes(key)))
    .map((key) => ({ key, hidden: layout.hidden.includes(key) }))
}

/** The layout with these widgets as wanted, in the places they had among them. */
export function applyArrangement(layout: Layout, shown: string[], wanted: ArrangedWidget[]): Layout {
  const keys = wanted.map((widget) => widget.key)
  const waiting = [...keys]
  const before = everyKey(layout, [...shown, ...keys])
  const order = before.map((key) => (keys.includes(key) ? waiting.shift()! : key))
  // Nobody moved anything: what the order does not name stays where the API puts it. One that comes back is named, so that
  // it is where it was in the list.
  const comesBack = wanted.some(({ key, hidden }) => !hidden && layout.hidden.includes(key) && !layout.order.includes(key))
  const isMoved = order.some((key, index) => key !== before[index])
  return {
    order: isMoved || comesBack ? order : layout.order,
    hidden: [...layout.hidden.filter((key) => !keys.includes(key)), ...wanted.filter((widget) => widget.hidden).map((widget) => widget.key)],
  }
}

/** The member's quick actions with these as wanted: new ones come last, and what this app does not know or is off now stays. */
export function chosenActions(own: string[], wanted: ArrangedWidget[]): string[] {
  const off = wanted.filter((action) => action.hidden).map((action) => action.key)
  return [...own.filter((key) => !off.includes(key)), ...wanted.filter(({ key, hidden }) => !hidden && !own.includes(key)).map((action) => action.key)]
}

/** The same with the widget one place up or down; null when there is none on that side. */
export function movedWidget(widgets: ArrangedWidget[], key: string, step: -1 | 1): ArrangedWidget[] | null {
  const keys = widgets.map((widget) => widget.key)
  return movedOrder(keys, keys, key, step)?.map((moved) => widgets.find((widget) => widget.key === moved)!) ?? null
}

/** Whether two layouts say the same, whatever the order in which they hide. */
export const isSameLayout = (a: Layout, b: Layout): boolean => JSON.stringify([a.order, [...a.hidden].sort()]) === JSON.stringify([b.order, [...b.hidden].sort()])

// --- a home page with a hero (WidgetLooks) ----------------------------------------------------------------------------------
// Without one, everything stays where the API puts it.

type Placed = { key: string; size: string }
type LooksOf = (key: string) => WidgetLooks

const rankOf = ({ key, size }: Placed, looks: LooksOf): number => (looks(key).hero ? 0 : (looks(key).place ?? (size === 'sm' ? 10 : size === 'full' ? 20 : 50)))

/** The member's order, with a hero that it does not name yet in front: it came after they arranged the page. */
export function orderWithHero(order: string[], shown: string[], looks: LooksOf): string[] {
  const hero = shown.find((key) => looks(key).hero)
  return hero && order.length && !order.includes(hero) ? [hero, ...order] : order
}

/** The widgets as the page shows them. The API has the member's order in them; where there is none, the hero and its looks say. */
export function homeWidgets<T extends Placed>(widgets: T[], order: string[], looks: LooksOf): T[] {
  const hero = widgets.find(({ key }) => looks(key).hero)
  if (!hero || order.includes(hero.key)) return widgets
  if (order.length) return [hero, ...widgets.filter((widget) => widget !== hero)]
  return [...widgets].sort((a, b) => rankOf(a, looks) - rankOf(b, looks))
}

const kindOf = (size: string): string => (size === 'sm' || size === 'full' ? size : 'card')

/** Tiles and cards with nothing to say go behind the other tiles and cards, and such a card is a small one. */
export function quietLast<T extends Placed>(widgets: T[], quiet: string[]): T[] {
  const isQuiet = ({ key }: T): boolean => quiet.includes(key)
  const kinds = [...new Set(widgets.map(({ size }) => kindOf(size)))]
  return kinds.flatMap((kind) => {
    const these = widgets.filter(({ size }) => kindOf(size) === kind)
    return [...these.filter((widget) => !isQuiet(widget)), ...these.filter(isQuiet).map((widget) => (kind === 'card' ? { ...widget, size: 'md' } : widget))]
  })
}

/** How many of the 12 columns each one gets, so that no row has a hole in it: tiles two to four in a row, cards two or three. */
export function homeColumns(sizes: string[]): { wide: number; phone: number }[] {
  const columns: { wide: number; phone: number }[] = []
  for (let from = 0; from < sizes.length; ) {
    const kind = kindOf(sizes[from]!)
    let to = from
    while (to < sizes.length && kindOf(sizes[to]!) === kind) to += 1
    if (kind === 'full') columns.push(...sizes.slice(from, to).map(() => ({ wide: 12, phone: 12 })))
    else if (kind === 'sm') {
      const count = to - from
      for (let left = count; left > 0; ) {
        // Not four and then one alone.
        const row = left === 5 ? 3 : Math.min(left, 4)
        for (let at = 0; at < row; at += 1) columns.push({ wide: 12 / row, phone: count % 2 && left - at === 1 ? 12 : 6 })
        left -= row
      }
    } else {
      for (let at = from; at < to; ) {
        let [row, width] = [0, 0]
        while (at + row < to && width + (sizes[at + row] === 'lg' ? 6 : 4) <= 12) width += sizes[at + row++] === 'lg' ? 6 : 4
        // One alone at the end keeps the width of a half.
        columns.push(...Array.from({ length: row }, () => ({ wide: row === 1 ? 6 : 12 / row, phone: 12 })))
        at += row
      }
    }
    from = to
  }
  return columns
}
