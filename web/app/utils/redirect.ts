// The return path after sign-in (`/auth/sign-in?redirect=/admin/users`). Only a path on this site is accepted, so
// a crafted link cannot send somebody who just signed in to another origin.
export function safeRedirect(value: unknown, fallback: string): string {
  const path = Array.isArray(value) ? value[0] : value
  if (typeof path !== 'string') return fallback
  if (!path.startsWith('/') || path.startsWith('//') || path.includes('\\') || path.includes('://')) return fallback
  return path
}
