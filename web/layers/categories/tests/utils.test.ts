import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { categoryColors } from '../app/utils/category-colors'
import { categoryIconChoices, categoryIcons } from '../app/utils/category-icons'
import { lookupKey, nameKey, nameMatches, searchKey, tagFilter } from '../app/utils/names'
import { movedOrder } from '../app/utils/category-tree'

const root = join(import.meta.dirname, '..', '..', '..', '..')
const support = join(root, 'api', 'app', 'Modules', 'Categories', 'Support')
const read = (...path: string[]) => readFileSync(join(...path), 'utf8')
const messages = (locale: string) => JSON.parse(read(import.meta.dirname, '..', 'i18n', 'locales', `${locale}.json`)) as { categories: Record<string, Record<string, string>> }

describe('icons', () => {
  // What the shell registers (app/plugins/shell.ts) is there for this layer too.
  const shell = [...read(root, 'web', 'app', 'plugins', 'shell.ts').matchAll(/^ {4}'?([a-z0-9-]+)'?: [A-Z]\w+,$/gm)].map((match) => match[1]!)
  const known = new Set([...Object.keys(categoryIcons), ...shell])

  it('knows every icon of the default and system categories of the API, and offers it', () => {
    const used = new Set<string>()
    for (const [, name] of read(support, 'DefaultCategories.php').matchAll(/'icon' => '([a-z0-9-]+)'/g)) used.add(name!)
    for (const [, ...names] of read(support, 'SystemCategories.php').matchAll(/self::\w+ => '([a-z0-9-]+)'|'([a-z0-9-]+)', \$grey/g)) used.add(names.find(Boolean)!)
    expect(used.size).toBeGreaterThan(60)
    expect([...used].filter((name) => !known.has(name))).toEqual([])
    expect([...used].filter((name) => !categoryIconChoices.includes(name))).toEqual([])
  })

  it('offers only icons it can show, once, each with a name of its own in both languages', () => {
    expect(categoryIconChoices.filter((name) => !known.has(name))).toEqual([])
    expect(new Set(categoryIconChoices).size).toBe(categoryIconChoices.length)
    for (const locale of ['ar', 'en']) {
      const labels = messages(locale).categories.icons!
      expect(Object.keys(labels).sort()).toEqual([...categoryIconChoices].sort())
      expect(new Set(Object.values(labels)).size).toBe(categoryIconChoices.length)
    }
  })
})

describe('colours', () => {
  const luminance = (hex: string): number => {
    const [r, g, b] = [1, 3, 5].map((at) => parseInt(hex.slice(at, at + 2), 16) / 255).map((value) => (value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4))
    return 0.2126 * r! + 0.7152 * g! + 0.0722 * b!
  }
  const contrast = (a: string, b: string): number => {
    const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x)
    return (light! + 0.05) / (dark! + 0.05)
  }

  it('stand out on ground, surface and the marked option', () => {
    const token = (name: string) => new RegExp(`--color-${name}: (#[0-9a-f]{6})`).exec(read(root, 'web', 'app', 'assets', 'css', 'main.css'))![1]!
    for (const { value } of categoryColors) {
      for (const background of ['ground', 'surface', 'primary-soft']) expect(contrast(value, token(background))).toBeGreaterThan(4)
    }
  })

  it('hold every colour the API gives its default categories', () => {
    const used = [...read(support, 'DefaultCategories.php').matchAll(/'(#[0-9A-F]{6})'/g)].map((match) => match[1])
    expect(categoryColors.map(({ value }) => value).sort()).toEqual(used.sort())
  })
})

describe('names', () => {
  it.each([
    ['أكْل', 'اكل'],
    ['هدايا العيـــد', 'هدايا العيد'],
    ['زكاة', 'زكاه'],
    ['مصطفى', 'مصطفي'],
    ['٢٠٢٧', '2027'],
    ['  Aswan   Trip ', 'aswan trip'],
    ['Ｅｉｄ', 'eid'],
  ])('takes %s for %s', (a, b) => {
    expect(nameKey(a)).toBe(nameKey(b))
  })

  it('finds accented letters without the accents, but does not take them for one name', () => {
    expect(searchKey('Cafés')).toContain('cafe')
    expect(nameKey('café')).not.toBe(nameKey('cafe'))
  })

  it.each([
    ['كهرباء', 'الكهرباء', true],
    ['الكهرباء', 'كهرباء', true],
    ['الزكاة والصدقات', 'زكاة', true],
    ['رسوم البنك', 'بنك', true],
    // On the way to "الكهرباء".
    ['الكهرباء', 'ال', true],
    ['الكهرباء', 'الك', true],
    ['مياه', 'الكهرباء', false],
  ])('in %s, looking for %s: %s', (name, query, found) => {
    expect(nameMatches(name, query)).toBe(found)
  })

  it('keeps "ال" in the name as the API compares it', () => {
    expect(lookupKey('الكهرباء')).toBe('كهرباء')
    expect(nameKey('الكهرباء')).toBe('الكهرباء')
  })

  it('asks for tags without the "ال" at the start only: the API looks for the text as it is', () => {
    expect(tagFilter(' الكهرباء ')).toBe('كهرباء')
    expect(tagFilter('رحلة الغردقة')).toBe('رحلة الغردقة')
    expect(tagFilter('ال')).toBe('ال')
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
