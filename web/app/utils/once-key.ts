/**
 * The `Idempotency-Key` of one thing a person records. The API runs a request with the same key and the same body
 * once and answers a repeat with the first answer, so trying again after a lost answer cannot record money twice.
 *
 *   const once = createOnceKey()                       // in the setup of the form
 *   await api.post('/dues', body, { headers: { 'Idempotency-Key': once.keyFor(body) } })
 *   once.renew()                                       // after a success: what is sent next is something new
 *
 * The key stays while the body does. A corrected body gets a new one: the API refuses an old key with another body.
 * It lives in memory only.
 */
export function createOnceKey() {
  let key: string | null = null
  let sent = ''

  function keyFor(body: unknown): string {
    const text = JSON.stringify(body)
    if (key === null || text !== sent) {
      key = [...crypto.getRandomValues(new Uint8Array(16))].map((byte) => byte.toString(16).padStart(2, '0')).join('')
      sent = text
    }
    return key
  }

  function renew(): void {
    key = null
  }

  return { keyFor, renew }
}
