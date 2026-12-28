// The public pages in both languages. A new page under layers/site/app/pages goes into this list.
const pages = ['/', '/privacy', '/terms', '/support']

export default defineEventHandler((event) => {
  setHeader(event, 'Content-Type', 'application/xml; charset=utf-8')
  const site = useRuntimeConfig(event).public.siteUrl.replace(/\/$/, '')
  const address = (page: string, locale: 'ar' | 'en'): string => site + (locale === 'ar' ? page : `/en${page === '/' ? '' : page}`)
  const urls = pages.flatMap((page) =>
    (['ar', 'en'] as const).map(
      (locale) =>
        `  <url><loc>${address(page, locale)}</loc>${(['ar', 'en'] as const).map((other) => `<xhtml:link rel="alternate" hreflang="${other}" href="${address(page, other)}"/>`).join('')}</url>`,
    ),
  )
  return `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">\n${urls.join('\n')}\n</urlset>\n`
})
