// The public pages are for search engines, the product is not (infra/deploy/Caddyfile says noindex as well).
export default defineEventHandler((event) => {
  setHeader(event, 'Content-Type', 'text/plain; charset=utf-8')
  const site = useRuntimeConfig(event).public.siteUrl.replace(/\/$/, '')
  return ['User-agent: *', ...['app', 'admin', 'auth', 'invites'].flatMap((path) => [`Disallow: /${path}`, `Disallow: /en/${path}`]), '', `Sitemap: ${site}/sitemap.xml`, ''].join('\n')
})
