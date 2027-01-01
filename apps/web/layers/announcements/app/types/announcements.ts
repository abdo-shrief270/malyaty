// The shapes of packages/contracts/openapi/announcements.yaml. The text is plain text: never show it as HTML.

export type AnnouncementAudience = 'all' | 'personal' | 'freelance' | 'company'
export type AnnouncementState = 'draft' | 'planned' | 'showing' | 'ended'

/** What somebody in the app is shown. */
export interface Announcement {
  id: string
  text: { ar: string; en: string }
  /** A page of the app, such as `/app/invoices`. */
  opens: string | null
  /** The line goes away at this moment. */
  ends_at: string | null
}

export interface AdminAnnouncement {
  id: string
  text_ar: string | null
  text_en: string | null
  audience: AnnouncementAudience
  opens: string | null
  starts_at: string | null
  ends_at: string | null
  is_published: boolean
  published_at: string | null
  state: AnnouncementState
  seen: number
  closed: number
  created_at: string
}
