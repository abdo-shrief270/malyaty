import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { pausedWords } from './fixtures/admin'

// The panel shows the sentence people read when nobody typed one, and no endpoint gives it: it is the text of the API
// for `module_paused`.
const root = join(import.meta.dirname, '..', '..', '..', '..', '..')

describe.each(['ar', 'en'] as const)('the standard sentence in %s', (language) => {
  const ofApi = /'module_paused' => '([^']+)'/.exec(readFileSync(join(root, `apps/api/app/Modules/Kernel/lang/${language}/errors.php`), 'utf8'))?.[1]

  it.each(['ar', 'en'])('reads the same in the panel (%s.json)', (file) => {
    const texts = JSON.parse(readFileSync(join(root, `apps/web/layers/admin/i18n/locales/${file}.json`), 'utf8')) as { admin: { modules: { standard: Record<string, string> } } }
    expect(ofApi).toBeTruthy()
    expect(texts.admin.modules.standard[language]).toBe(ofApi)
    expect(pausedWords[language]).toBe(ofApi)
  })
})
