// Leaving the single-page app on purpose. After signing out, and after an impersonation ends, the browser holds
// another identity: a full page load drops every piece of state the previous one left in memory, in the shell and
// in every feature layer.
export function hardNavigate(path: string): void {
  window.location.assign(path)
}
