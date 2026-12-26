/**
 * Whether a change that failed may have been made all the same: the connection broke, a proxy answered, or the server
 * failed on the way. What is on screen has to be asked for again, and adding again could make a second one.
 */
export function isAnswerLost(error: unknown): boolean {
  // Not from the API at all: its answer broke off, or was empty.
  if (!isApiError(error)) return true
  return error.is('network_error', 'invalid_response') || error.status >= 500
}
