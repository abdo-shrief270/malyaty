import { readFileSync, readdirSync } from 'node:fs'
import { basename, join } from 'node:path'
import { describe, expect, it } from 'vitest'

// Nuxt imports everything in utils/, composables/ and components/ of all layers by its name alone. When two layers use one name, one of
// them silently gets the function of the other, and only a try of both together shows it.
const root = join(import.meta.dirname, '../..')
const apps = [join(root, 'app'), ...readdirSync(join(root, 'layers')).map((layer) => join(root, 'layers', layer, 'app'))]

function filesIn(folder: string, end: string): string[] {
  try {
    return readdirSync(folder, { recursive: true, encoding: 'utf8' }).filter((file) => file.endsWith(end)).map((file) => join(folder, file))
  } catch {
    return []
  }
}

function twice(names: Array<[name: string, file: string]>): string[] {
  const seen = new Map<string, string[]>()
  for (const [name, file] of names) seen.set(name, [...(seen.get(name) ?? []), file.slice(root.length + 1)])
  return [...seen].filter(([, files]) => files.length > 1).map(([name, files]) => `${name}: ${files.join(', ')}`)
}

describe('auto-imports', () => {
  it('have a name of their own in all layers', () => {
    const names = apps
      .flatMap((app) => ['utils', 'composables'].flatMap((folder) => filesIn(join(app, folder), '.ts')))
      .flatMap((file) => [...readFileSync(file, 'utf8').matchAll(/^export (?:async )?(?:function|const|class) (\w+)/gm)].map((match): [string, string] => [match[1]!, file]))
    expect(names.length).toBeGreaterThan(100)
    expect(twice(names)).toEqual([])
  })

  it('holds for components too', () => {
    expect(twice(apps.flatMap((app) => filesIn(join(app, 'components'), '.vue').map((file): [string, string] => [basename(file), file])))).toEqual([])
  })
})
