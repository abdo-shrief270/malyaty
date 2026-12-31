import { createHash } from 'node:crypto'

// What a page of the static build may load and where it may send things, written into each page as it is built, since
// only then are its inline scripts (Nuxt's configuration and import map) known. So a script that somebody manages to
// put into a page does not run, and cannot send what it reads to another site.
// `frame-ancestors` works only as a header: infra/deploy/Caddyfile sends it.

const INLINE_SCRIPT = /<script(?![^>]*\ssrc=)(?![^>]*type="application\/json")[^>]*>([\s\S]*?)<\/script>/g

export function contentSecurityPolicy(html: string, apiBase: string): string {
  const inline = [...html.matchAll(INLINE_SCRIPT)].map(([, code]) => `'sha256-${createHash('sha256').update(code!).digest('base64')}'`)
  const api = apiBase ? ` ${new URL(apiBase).origin}` : ''
  return [
    "default-src 'self'",
    `script-src ${["'self'", ...new Set(inline)].join(' ')}`,
    // Vue writes style attributes.
    "style-src 'self' 'unsafe-inline'",
    // Receipts and other files are shown straight from the API.
    `img-src 'self' data: blob:${api}`,
    `connect-src 'self'${api}`,
    "object-src 'none'",
    "base-uri 'self'",
    "form-action 'self'",
  ].join('; ')
}

export function withContentSecurityPolicy(html: string, apiBase: string): string {
  // After the charset, which has to come first; before every script.
  return html.replace(/<meta charset="[^"]*">/, (charset) => `${charset}<meta http-equiv="Content-Security-Policy" content="${contentSecurityPolicy(html, apiBase)}">`)
}
