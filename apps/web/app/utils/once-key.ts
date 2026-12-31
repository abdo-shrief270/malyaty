/**
 * The `Idempotency-Key` of one thing a person records. The API runs a request with the same key and the same body
 * once and answers a repeat with the first answer, so trying again after a lost answer cannot record money twice.
 *
 *   const once = createOnceKey()                       // in the setup of the form
 *   await api.post('/dues', body, { headers: { 'Idempotency-Key': once.keyFor(body) } })
 *   once.renew()                                       // after a success: what is sent next is something new
 *
 * Each body has its own key and keeps it, also when another one is sent in between: a first attempt whose answer got
 * lost, a corrected one that is refused, and then the first one again, is still one entry. A corrected body gets
 * another key because the API refuses an old key with a new body. renew(body) is for that one alone. The keys live in
 * memory only.
 */
export function createOnceKey() {
  const keys = new Map<string, string>()

  function keyFor(body: unknown): string {
    const text = JSON.stringify(body)
    const key = keys.get(text) ?? [...crypto.getRandomValues(new Uint8Array(16))].map((byte) => byte.toString(16).padStart(2, '0')).join('')
    keys.set(text, key)
    return key
  }

  function renew(...body: [unknown?]): void {
    if (body.length) keys.delete(JSON.stringify(body[0]))
    else keys.clear()
  }

  return { keyFor, renew }
}
