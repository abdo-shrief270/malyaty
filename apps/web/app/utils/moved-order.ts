/**
 * Moves one item of a group up (-1) or down (1) past its neighbour on screen. `group` is the whole group in its order, which
 * comes back complete; `shown` are the ones on screen, so what is hidden is passed over. Null when there is no neighbour on
 * that side.
 */
export function movedOrder(group: string[], shown: string[], id: string, step: -1 | 1): string[] | null {
  const visible = group.filter((item) => shown.includes(item))
  const at = visible.indexOf(id)
  const neighbour = visible[at + step]
  if (at === -1 || neighbour === undefined) return null
  const rest = group.filter((item) => item !== id)
  rest.splice(rest.indexOf(neighbour) + (step === 1 ? 1 : 0), 0, id)
  return rest
}
