// The web app manifest in Arabic; en/manifest.webmanifest.ts is the English one.
export default defineEventHandler((event) => {
  setHeader(event, 'Content-Type', 'application/manifest+json')
  return webAppManifest('ar')
})
