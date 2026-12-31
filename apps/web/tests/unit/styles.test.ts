import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const css = join(import.meta.dirname, '..', '..', 'app', 'assets', 'css')

describe('main.css', () => {
  it('has Tailwind read the feature layers, or their classes would be missing from the build', () => {
    const source = /@source "([^"]+)"/.exec(readFileSync(join(css, 'main.css'), 'utf8'))?.[1]
    expect(source && join(css, source)).toBe(join(import.meta.dirname, '..', '..', 'layers'))
  })
})
