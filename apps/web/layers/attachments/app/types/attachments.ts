// Shapes of /packages/contracts/openapi/attachments.yaml.

export type AttachmentKind = 'receipt' | 'contract' | 'warranty' | 'invoice' | 'statement' | 'other'

export type AttachmentMime =
  | 'image/jpeg'
  | 'image/png'
  | 'image/webp'
  | 'image/heic'
  | 'image/heif'
  | 'application/pdf'
  | 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
  | 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
  | 'text/csv'
  | 'text/plain'

export interface Attachment {
  id: string
  attachable_type: string
  attachable_id: string
  kind: AttachmentKind
  original_name: string
  /** Read from the content by the API. */
  mime: AttachmentMime
  /** Bytes. */
  size: number
  expires_on: string | null
  uploaded_by: string
  created_at: string
  /** Works for five minutes without a session: use it at once or ask for a fresh one, never keep or log it. */
  download_url: string
  download_url_expires_at: string
}

/** The record a file hangs on: `{ type: 'due', id: due.id }`. */
export interface AttachmentTarget {
  type: string
  id: string
}
