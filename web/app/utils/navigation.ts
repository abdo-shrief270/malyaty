// Leaving the single-page app on purpose. After signing out, when the session ended, and after an impersonation
// ends, the browser holds another identity: a full page load drops every piece of state the previous one left in
// memory, in the shell and in every feature layer.
export function hardNavigate(path: string): void {
  leaveUnasked()
  window.location.assign(path)
}

/** A file the API sends as a download: the page that is open stays. */
export function startDownload(url: string): void {
  const link = document.createElement('a')
  link.href = url
  link.rel = 'noreferrer'
  link.click()
}

/**
 * A form with unsaved text asks before its page is left (`beforeunload`). Not here: the session it was typed in is over,
 * so it cannot be saved any more, and "stay" would keep the previous identity's data on screen.
 */
function leaveUnasked(): void {
  window.addEventListener('beforeunload', (event) => event.stopImmediatePropagation(), { capture: true })
}

/** The same for the page that is open, when the session turns out to belong to somebody else (useIdentity()). */
export function hardReload(): void {
  leaveUnasked()
  window.location.reload()
}

/** A path of this site without its language prefix and trailing slash: `/en/app/settings/` is `/app/settings`. */
export function barePath(path: string): string {
  return path.replace(/^\/[a-z]{2}(?=\/|$)/, '').replace(/\/+$/, '') || '/'
}
