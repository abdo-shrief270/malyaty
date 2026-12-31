// The web app manifest in English.
export default defineEventHandler((event) => {
  setHeader(event, 'Content-Type', 'application/manifest+json')
  return webAppManifest('en')
})
