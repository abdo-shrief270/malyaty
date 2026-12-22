// The return path after sign-in (`/auth/sign-in?redirect=/admin/users`). Only a path on this site is accepted, so
// a crafted link cannot send somebody who just signed in to another origin.
//
// The checks are on the raw text and not only on the parsed address: browsers drop tabs and line breaks and read
// `\` as `/`, so `/\t/evil.example` and `/\evil.example` both mean `//evil.example`, which is another host.
export function safeRedirect(value: unknown, fallback: string): string {
  const path = Array.isArray(value) ? value[0] : value
  if (typeof path !== 'string' || !path.startsWith('/')) return fallback
  if (/[\u0000-\u0020\u007f\\]/.test(path)) return fallback // eslint-disable-line no-control-regex

  // `//` in the path part is a host at the start and never an address of this app further in.
  const pathname = path.split(/[?#]/, 1)[0] ?? ''
  if (pathname.includes('//')) return fallback

  try {
    const here = 'https://same-site.invalid'
    const url = new URL(path, here)
    // `/.//evil.example` resolves to a path that starts with two slashes.
    if (url.origin !== here || url.pathname.startsWith('//')) return fallback
  } catch {
    return fallback
  }
  return path
}
