import { readdirSync, readFileSync, existsSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

// CLAUDE.md rule 9: every key exists in both `ar` and `en`. Checked for the app and for every layer in layers/.
const root = join(import.meta.dirname, '..', '..')

function localeDirs(): string[] {
  const dirs = [join(root, 'i18n', 'locales')]
  const layers = join(root, 'layers')
  for (const entry of readdirSync(layers, { withFileTypes: true })) {
    const dir = join(layers, entry.name, 'i18n', 'locales')
    if (entry.isDirectory() && existsSync(dir)) dirs.push(dir)
  }
  return dirs
}

function keys(value: unknown, prefix = ''): string[] {
  if (value === null || typeof value !== 'object' || Array.isArray(value)) return [prefix]
  return Object.entries(value).flatMap(([k, v]) => keys(v, prefix ? `${prefix}.${k}` : k))
}

function load(dir: string, locale: string): string[] {
  return keys(JSON.parse(readFileSync(join(dir, `${locale}.json`), 'utf8'))).sort()
}

describe('translations', () => {
  it.each(localeDirs())('ar and en have the same keys in %s', (dir) => {
    expect(load(dir, 'ar')).toEqual(load(dir, 'en'))
  })

  // The words of the API's own Arabic texts (apps/api/app/Modules/*/lang/ar), so a screen and an error agree.
  it.each(localeDirs())('calls one thing by one name in Arabic in %s', (dir) => {
    const text = readFileSync(join(dir, 'ar.json'), 'utf8')
    expect(text).not.toMatch(/الدخول بخطوتين|المساحة|المساحات|خطتك|ميزات/)
  })

  it('names the product through app.name in both languages', () => {
    const dir = join(root, 'i18n', 'locales')
    expect(load(dir, 'ar')).toContain('app.name')
    expect(load(dir, 'en')).toContain('app.name')
  })
})
