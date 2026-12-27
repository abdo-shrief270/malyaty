import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { basename, join } from 'node:path'
import { describe, expect, it } from 'vitest'

// The shell stands without any feature layer (CLAUDE.md rule 5). What a layer exports is auto-imported in the shell too, so
// nothing else would say that it is used there.
const root = join(import.meta.dirname, '..', '..')
const files = (dir: string, kind: RegExp): string[] =>
  existsSync(dir) ? readdirSync(dir, { recursive: true, encoding: 'utf8' }).filter((name) => kind.test(name)).map((name) => join(dir, name)) : []
const read = (path: string): string => readFileSync(path, 'utf8')

/** Without comments, which may name anything. */
const shell = files(join(root, 'app'), /\.(vue|ts)$/).map((path) => ({ path: path.slice(root.length + 1), code: read(path).replace(/\/\*[\s\S]*?\*\/|<!--[\s\S]*?-->|(^|\s)\/\/.*$/gm, '') }))
const layers = readdirSync(join(root, 'layers')).map((name) => join(root, 'layers', name, 'app'))

describe('the shell', () => {
  it('uses no composable, helper or component of a layer', () => {
    const exported = layers.flatMap((layer) => [
      ...['composables', 'utils'].flatMap((dir) => files(join(layer, dir), /\.ts$/)).flatMap((path) => [...read(path).matchAll(/^export (?:async )?(?:function|const) (\w+)/gm)].map((match) => match[1]!)),
      ...files(join(layer, 'components'), /\.vue$/).map((path) => basename(path, '.vue')),
    ])
    expect(exported).toContain('useCategories')
    const uses = (code: string, name: string): boolean => new RegExp(`(?<![\\w.'"-])${name}\\b(?!['":-])`).test(code) && !new RegExp(`\\b(?:const|let|function) ${name}\\b`).test(code)
    const used = shell.flatMap(({ path, code }) => [...new Set(exported)].filter((name) => uses(code, name)).map((name) => `${path}: ${name}`))
    expect(used).toEqual([])
    expect(shell.filter(({ code }) => /#layers|\/layers\//.test(code))).toEqual([])
  })

  it('has every icon it names', () => {
    const own = new Set([...read(join(root, 'app', 'plugins', 'shell.ts')).matchAll(/^ {4}'?([a-z0-9-]+)'?: [A-Z]\w*,$/gm)].map((match) => match[1]!))
    const named = shell.filter(({ path }) => path.endsWith('.vue')).flatMap(({ path, code }) => [...code.matchAll(/<Ui\w+[^>]*?\s(?:icon|name|action-icon)="([a-z0-9-]+)"/g)].filter((match) => /<Ui(Icon|Button|IconButton|EmptyState|ActionTile)\b/.test(match[0])).map((match) => ({ path, icon: match[1]! })))
    expect(named.length).toBeGreaterThan(5)
    expect(named.filter(({ icon }) => !own.has(icon))).toEqual([])
  })
})
