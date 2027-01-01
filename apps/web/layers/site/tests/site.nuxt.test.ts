import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { FakeApi } from '../../../tests/support/fake-api'
import { isolateTests, open } from '../../../tests/support/nuxt'

// The public pages. The keys of the legal pages are put together from the sections a page lists, so a missing one would
// only show as its own name on the page.
isolateTests()

const pages = ['/', '/privacy', '/terms', '/support']
const all = pages.flatMap((page) => [page, page === '/' ? '/en' : `/en${page}`])

describe('the public pages', () => {
  it.each(all)('%s has all its words and asks the API nothing', async (path) => {
    const api = new FakeApi(null)
    const { wrapper } = await open(path, api)
    expect(wrapper.text().length).toBeGreaterThan(200)
    expect(wrapper.text()).not.toMatch(/\bsite\.|\{(app|operator|date|email)\}/)
    expect(api.requests).toEqual([])
  })

  it('shows every section of the legal pages that has words', async () => {
    const words = JSON.parse(readFileSync(join(import.meta.dirname, '../i18n/locales/en.json'), 'utf8')).site
    for (const page of ['privacy', 'terms'] as const) {
      const { wrapper } = await open(`/en/${page}`, new FakeApi(null))
      const shown = wrapper.text()
      for (const section of Object.values<{ title: string; text?: string; after?: string; items?: Record<string, string> }>(words[page].sections)) {
        for (const text of [section.title, section.text, section.after, ...Object.values(section.items ?? {})]) {
          if (text) expect(shown).toContain(text.replaceAll('{app}', 'Malyaty'))
        }
      }
      wrapper.unmount()
    }
  })

  it('tells in both languages what stays of the requests to Claude, and that support may write a note', async () => {
    for (const [path, cost, note] of [
      ['/en/privacy', /What each request to Claude cost us.+without you/, /A short note .+ not in the copy/],
      ['/privacy', /تكلفة كل طلب إلى Claude.+بدونك/, /ملاحظة قصيرة .+ ليست في النسخة/],
    ] as const) {
      const { wrapper } = await open(path, new FakeApi(null))
      const lines = wrapper.findAll('li').map((line) => line.text())
      expect(lines.filter((line) => cost.test(line))).toHaveLength(1)
      expect(lines.filter((line) => note.test(line))).toHaveLength(1)
      wrapper.unmount()
    }
  })

  it('names every page in the sitemap', () => {
    const files = readdirSync(join(import.meta.dirname, '../app/pages')).map((name) => name.replace(/\.vue$/, '')).map((name) => (name === 'index' ? '/' : `/${name}`))
    const listed = readFileSync(join(import.meta.dirname, '../server/routes/sitemap.xml.ts'), 'utf8')
    for (const file of files) expect(listed).toContain(`'${file}'`)
  })
})
