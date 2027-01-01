import type { AdminAnnouncement } from '../types/announcements'

/** What an announcement is called in the panel: its text, in the other language when a draft has only that one. */
export function announcementText({ text_ar: ar, text_en: en }: AdminAnnouncement, locale: string): string {
  return (locale === 'ar' ? (ar ?? en) : (en ?? ar)) ?? ''
}
