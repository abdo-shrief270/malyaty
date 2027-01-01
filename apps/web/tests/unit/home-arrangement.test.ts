import { describe, expect, it } from 'vitest'
import { applyArrangement, arrangedWidgets, homeColumns, homeWidgets, movedWidget, orderWithHero, quietLast } from '../../app/utils/home-arrangement'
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

describe('a home page with a hero', () => {
  const looks = (key: string) => ({ spend: { hero: true }, next: { place: 30 } } as Record<string, { hero?: boolean; place?: number }>)[key] ?? {}
  const page = [{ key: 'ask', size: 'full' }, { key: 'budgets', size: 'md' }, { key: 'accounts', size: 'sm' }, { key: 'spend', size: 'lg' }, { key: 'next', size: 'md' }, { key: 'dues', size: 'sm' }]
  const keys = (widgets: { key: string }[]) => widgets.map(({ key }) => key)

  it('opens with it, then the tiles, then what has a place', () => {
    expect(keys(homeWidgets(page, [], looks))).toEqual(['spend', 'accounts', 'dues', 'ask', 'next', 'budgets'])
    expect(homeWidgets(page.filter(({ key }) => key !== 'spend'), [], looks)).toEqual(page.filter(({ key }) => key !== 'spend'))
  })
  it('follows the member, and puts a hero in front that they never placed', () => {
    expect(homeWidgets(page, ['ask', 'spend'], looks)).toEqual(page)
    expect(keys(homeWidgets(page, ['ask', 'budgets'], looks))).toEqual(['spend', 'ask', 'budgets', 'accounts', 'next', 'dues'])
    expect(orderWithHero(['ask'], keys(page), looks)).toEqual(['spend', 'ask'])
    expect(orderWithHero([], keys(page), looks)).toEqual([])
    expect(orderWithHero(['ask', 'spend'], keys(page), looks)).toEqual(['ask', 'spend'])
  })
  it('lets what has nothing to say wait behind its like', () => {
    expect(quietLast([{ key: 'a', size: 'sm' }, { key: 'b', size: 'sm' }, { key: 'c', size: 'lg' }, { key: 'd', size: 'md' }], ['a', 'c'])).toEqual([
      { key: 'b', size: 'sm' }, { key: 'a', size: 'sm' }, { key: 'd', size: 'md' }, { key: 'c', size: 'md' },
    ])
  })
  it('fills its rows', () => {
    const wide = (...sizes: string[]) => homeColumns(sizes).map((column) => column.wide)
    expect(wide('sm', 'sm', 'sm', 'full', 'md', 'lg', 'md', 'md', 'md')).toEqual([4, 4, 4, 12, 6, 6, 4, 4, 4])
    expect(wide('sm', 'sm', 'sm', 'sm', 'sm')).toEqual([4, 4, 4, 6, 6])
    expect(wide('sm', 'sm', 'sm', 'sm', 'sm', 'sm')).toEqual([3, 3, 3, 3, 6, 6])
    expect(wide('sm', 'lg')).toEqual([12, 6])
    expect(homeColumns(['sm', 'sm', 'sm']).map((column) => column.phone)).toEqual([6, 6, 12])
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
