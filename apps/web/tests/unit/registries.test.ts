import { beforeEach, describe, expect, it } from 'vitest'
import {
  clearRegistries,
  listHeaderActions,
  listSettingsSections,
  navDefinition,
  quickActionDefinition,
  registerHeaderActions,
  registerIcons,
  registerNav,
  registerQuickActions,
  registerSettingsSections,
  registerTopLine,
  registerWidgets,
  resolveIcon,
  topLineComponent,
  widgetComponent,
} from '../../app/utils/registries'

const Icon = { render: () => null }

describe('registries', () => {
  beforeEach(clearRegistries)

  it('answers nothing for a key nobody registered', () => {
    expect(navDefinition('ghost')).toBeUndefined()
    expect(widgetComponent('ghost')).toBeUndefined()
    expect(quickActionDefinition('ghost')).toBeUndefined()
    expect(topLineComponent()).toBeNull()
    expect(resolveIcon('ghost')).toBeNull()
    expect(resolveIcon(undefined)).toBeNull()
  })

  it('collects entries from several layers', () => {
    registerNav({ cards: { label: 'cards.nav' } })
    registerNav({ budgets: { label: 'budgets.nav', icon: Icon } })
    registerWidgets({ card_due: Icon })
    registerQuickActions({ 'card.payment': { label: 'cards.pay', icon: 'card', to: '/app/cards/pay' } })
    registerIcons({ card: Icon })
    registerHeaderActions({ bell: Icon })
    registerHeaderActions({ search: Icon })
    expect(listHeaderActions().map(([key]) => key)).toEqual(['bell', 'search'])
    registerTopLine(Icon)
    expect(topLineComponent()).toBe(Icon)
    expect(navDefinition('cards')?.label).toBe('cards.nav')
    expect(navDefinition('budgets')?.icon).toBe(Icon)
    expect(widgetComponent('card_due')).toBe(Icon)
    expect(quickActionDefinition('card.payment')?.to).toBe('/app/cards/pay')
    expect(resolveIcon('card')).toBe(Icon)
    expect(resolveIcon(Icon)).toBe(Icon)
  })

  it('orders settings sections and replaces one with the same key', () => {
    registerSettingsSections([
      { key: 'b', group: 'account', label: 'b', to: '/b' },
      { key: 'a', group: 'account', label: 'a', to: '/a', order: 10 },
    ])
    registerSettingsSections([{ key: 'b', group: 'account', label: 'b2', to: '/b', order: 5 }])
    expect(listSettingsSections().map((section) => section.label)).toEqual(['b2', 'a'])
  })
})
