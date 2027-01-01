/** `AiConsent` of packages/contracts/openapi/ai.yaml. */
export interface AiConsent {
  is_available: boolean
  has_agreed: boolean
  /** To an older text, and not to the current one. Their chats are still there. */
  agreed_before: boolean
  agreed_at: string | null
  version: number
}
