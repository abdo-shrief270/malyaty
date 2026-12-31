import { createHash } from 'node:crypto'
import { describe, expect, it } from 'vitest'
import { withContentSecurityPolicy } from '../../scripts/content-security-policy'

const hash = (code: string) => `'sha256-${createHash('sha256').update(code).digest('base64')}'`

describe('the content security policy of a built page', () => {
  const page = '<html><head><meta charset="utf-8"><script type="importmap">{"imports":{}}</script><script type="module" src="/_nuxt/a.js" crossorigin></script></head>'
    + '<body><script>window.__NUXT__={}</script><script type="application/json" id="__NUXT_DATA__">[1]</script></body></html>'

  it('lets the scripts of the page run, and no other', () => {
    const [, policy] = /<meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="([^"]+)"><script/.exec(withContentSecurityPolicy(page, 'https://api.example.com/'))!
    expect(policy).toContain(`script-src 'self' ${hash('{"imports":{}}')} ${hash('window.__NUXT__={}')};`)
    expect(policy).toContain("connect-src 'self' https://api.example.com;")
    expect(policy).toContain("img-src 'self' data: blob: https://api.example.com;")
  })

  it('talks to its own address when the API has no other', () => {
    expect(withContentSecurityPolicy(page, '')).toContain("connect-src 'self';")
  })
})
