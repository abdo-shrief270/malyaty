import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

// Any module of the API can be named on a screen: under "Needs", in the audit log or beside a permission. Without its name
// people would read a key. The keys are in the manifests (apps/api/app/Modules/*/module.php).
const web = join(import.meta.dirname, '..', '..')
const modules = join(web, '..', 'api', 'app', 'Modules')
const keys = readdirSync(modules, { withFileTypes: true })
  .filter((entry) => entry.isDirectory())
  .flatMap((entry) => {
    try {
      return readFileSync(join(modules, entry.name, 'module.php'), 'utf8').match(/^ {4}'key' => '(\w+)'/m)?.[1] ?? []
    } catch {
      return []
    }
  })

describe('the modules of the API', () => {
  it.each(['ar', 'en'])('all have a name in %s', (locale) => {
    const files = [join(web, 'i18n'), ...readdirSync(join(web, 'layers')).map((layer) => join(web, 'layers', layer, 'i18n'))]
    const names = files.flatMap((folder) => {
      try {
        const { modules: named = {} } = JSON.parse(readFileSync(join(folder, 'locales', `${locale}.json`), 'utf8')) as { modules?: Record<string, { name?: string }> }
        return Object.keys(named).filter((key) => named[key]?.name)
      } catch {
        return []
      }
    })
    expect(keys).toContain('ai')
    expect(keys.filter((key) => !names.includes(key))).toEqual([])
  })
})
