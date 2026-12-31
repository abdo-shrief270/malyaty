/** `AiConsent` of packages/contracts/openapi/ai.yaml. */
export interface AiConsent {
  is_available: boolean
  has_agreed: boolean
  agreed_at: string | null
  version: number
}
