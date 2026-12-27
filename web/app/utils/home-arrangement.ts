import type { UiPrefs } from '~/types/api'
import { movedOrder } from './moved-order'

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

/** The same with the widget one place up or down; null when there is none on that side. */
export function movedWidget(widgets: ArrangedWidget[], key: string, step: -1 | 1): ArrangedWidget[] | null {
  const keys = widgets.map((widget) => widget.key)
  return movedOrder(keys, keys, key, step)?.map((moved) => widgets.find((widget) => widget.key === moved)!) ?? null
}

/** Whether two layouts say the same, whatever the order in which they hide. */
export const isSameLayout = (a: Layout, b: Layout): boolean => JSON.stringify([a.order, [...a.hidden].sort()]) === JSON.stringify([b.order, [...b.hidden].sort()])
