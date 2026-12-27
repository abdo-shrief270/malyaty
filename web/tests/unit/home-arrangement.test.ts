import { describe, expect, it } from 'vitest'
import { applyArrangement, arrangedWidgets, movedWidget } from '../../app/utils/home-arrangement'
import { movedOrder } from '../../app/utils/moved-order'

describe('arranging', () => {
  const draws = (key: string) => key !== 'tomorrow'
  const layout = { order: ['b', 'tomorrow', 'a', 'gone'], hidden: ['a', 'tomorrow', 'x'] }

  it('lists what is on the page and what is hidden, in order, without what this app cannot draw', () => {
    expect(arrangedWidgets(layout, ['b', 'c'], draws)).toEqual([{ key: 'b', hidden: false }, { key: 'a', hidden: true }, { key: 'c', hidden: false }, { key: 'x', hidden: true }])
  })

  it('leaves what it does not know in its place', () => {
    const wanted = [{ key: 'a', hidden: false }, { key: 'c', hidden: true }, { key: 'b', hidden: false }, { key: 'x', hidden: true }]
    expect(applyArrangement(layout, ['b', 'c'], wanted)).toEqual({ order: ['a', 'tomorrow', 'c', 'gone', 'b', 'x'], hidden: ['tomorrow', 'c', 'x'] })
  })

  it('names no order when nothing was moved', () => {
    const shown = [{ key: 'a', hidden: false }, { key: 'b', hidden: true }]
    expect(applyArrangement({ order: [], hidden: [] }, ['a', 'b'], shown)).toEqual({ order: [], hidden: ['b'] })
    // One that comes back is where it was in the list.
    expect(applyArrangement({ order: [], hidden: ['b'] }, ['a'], [{ key: 'b', hidden: false }, { key: 'a', hidden: false }])).toEqual({ order: ['b', 'a'], hidden: [] })
    expect(applyArrangement({ order: [], hidden: ['b'] }, ['a'], [{ key: 'a', hidden: false }, { key: 'b', hidden: false }])).toEqual({ order: ['a', 'b'], hidden: [] })
  })

  it('moves by one place, and not past the ends', () => {
    const widgets = ['a', 'b', 'c'].map((key) => ({ key, hidden: false }))
    expect(movedWidget(widgets, 'c', -1)?.map((widget) => widget.key)).toEqual(['a', 'c', 'b'])
    expect(movedWidget(widgets, 'c', 1)).toBeNull()
  })
})

describe('moving in a group', () => {
  const group = ['a', 'hidden', 'b', 'c']
  it('passes over what is not on screen and gives the whole group back', () => {
    expect(movedOrder(group, ['a', 'b', 'c'], 'b', -1)).toEqual(['b', 'a', 'hidden', 'c'])
    expect(movedOrder(group, ['a', 'b', 'c'], 'a', 1)).toEqual(['hidden', 'b', 'a', 'c'])
  })
  it('stops at the ends', () => {
    expect(movedOrder(group, ['a', 'b', 'c'], 'a', -1)).toBeNull()
    expect(movedOrder(group, ['a', 'b', 'c'], 'c', 1)).toBeNull()
  })
})
