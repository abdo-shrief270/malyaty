// The service worker (server/utils/pwa.ts), at the top so that it covers the whole site.
export default defineEventHandler((event) => {
  setHeader(event, 'Content-Type', 'text/javascript; charset=utf-8')
  return serviceWorker()
})
