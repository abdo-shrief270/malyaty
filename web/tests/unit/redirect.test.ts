import { describe, expect, it } from 'vitest'
import { safeRedirect } from '../../app/utils/redirect'

describe('safeRedirect', () => {
  it.each(['/app', '/en/app/settings/members?filter=active#top', '/invites/abc', '/admin/users', '/app?next=https://elsewhere.example', '/بحث'])('accepts %s', (path) => {
    expect(safeRedirect(path, '/fallback')).toBe(path)
  })

  it('reads the first of a repeated parameter', () => {
    expect(safeRedirect(['/app', '//evil.example'], '/fallback')).toBe('/app')
  })

  it.each([
    undefined,
    null,
    '',
    42,
    {},
    'app',
    'https://evil.example',
    '//evil.example',
    '///evil.example',
    '/\\evil.example',
    '\\\\evil.example',
    '/\t/evil.example',
    '/\n/evil.example',
    '\t//evil.example',
    ' //evil.example',
    '/.//evil.example',
    '/app/..//evil.example',
    '/x/%2e%2e//evil.example',
    'javascript:alert(1)',
    'data:text/html,x',
  ])('refuses %j', (value) => {
    expect(safeRedirect(value, '/fallback')).toBe('/fallback')
  })
})
