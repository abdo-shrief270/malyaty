export type Phone = 'apple' | 'android'

/** Which steps put the site on this device's home screen, or null on a computer. */
export function phoneOf({ userAgent, maxTouchPoints }: Pick<Navigator, 'userAgent' | 'maxTouchPoints'>): Phone | null {
  // An iPad calls itself a Mac, but no Mac has a touch screen.
  if (/iPhone|iPad|iPod/.test(userAgent) || (/Macintosh/.test(userAgent) && maxTouchPoints > 1)) return 'apple'
  return /Android/.test(userAgent) ? 'android' : null
}

/** Whether the site was opened from its icon on the home screen, not in a browser tab. */
export function isInstalledApp(): boolean {
  // `standalone` is Safari's own, on iPhone and iPad.
  return window.matchMedia('(display-mode: standalone)').matches || (navigator as { standalone?: boolean }).standalone === true
}
