/**
 * What this browser remembers of push: whom it was turned on for, and what the API was last told. It says whose the push is
 * when somebody else signs in here.
 */
export interface PushMark {
  user: string
  /** The id at the API (`push_devices`). */
  device: string
  endpoint: string
  language: string
  /** The session that turned it on is over, and the device at the API with it: tell the API again. */
  renew?: boolean
}

const MARK = 'notifications:push'
const HIDDEN = 'notifications:offer-hidden'

function read(key: string): string | null {
  try {
    return window.localStorage.getItem(key)
  } catch {
    return null
  }
}

function write(key: string, value: string | null): void {
  try {
    if (value === null) window.localStorage.removeItem(key)
    else window.localStorage.setItem(key, value)
  } catch {
    // Storage is blocked: it lasts for this visit only.
  }
}

export function readPushMark(): PushMark | null {
  try {
    return JSON.parse(read(MARK) ?? 'null') as PushMark | null
  } catch {
    return null
  }
}
export const writePushMark = (mark: PushMark | null): void => write(MARK, mark && JSON.stringify(mark))

/** The offer to turn it on was closed. It stays away on this device, whoever signs in. */
export const isPushOfferHidden = (): boolean => read(HIDDEN) !== null
export const hidePushOffer = (): void => write(HIDDEN, '1')
