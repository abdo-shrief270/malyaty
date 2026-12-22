// Leaving the single-page app on purpose. After signing out, when the session ended, and after an impersonation
// ends, the browser holds another identity: a full page load drops every piece of state the previous one left in
// memory, in the shell and in every feature layer.
export function hardNavigate(path: string): void {
  window.location.assign(path)
}

/** The same for the page that is open, when the session turns out to belong to somebody else (useIdentity()). */
export function hardReload(): void {
  window.location.reload()
}

/** A path of this site without its language prefix and trailing slash: `/en/app/settings/` is `/app/settings`. */
export function barePath(path: string): string {
  return path.replace(/^\/[a-z]{2}(?=\/|$)/, '').replace(/\/+$/, '') || '/'
}
