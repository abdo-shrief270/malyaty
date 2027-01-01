import type { AdminAnnouncement, Announcement } from '#layers/announcements/app/types/announcements'

const id = (n: number) => `01J9ZQ7K8M3N5P6R7S8TAN${String(n).padStart(4, '0')}`
export const ids = { invoices: id(1), work: id(2), salary: id(3), draft: id(4), planned: id(5) }

/** What somebody in the app gets. */
export const current: Announcement = {
  id: ids.invoices,
  text: { ar: 'الفواتير جاهزة: أرسل أول فاتورة لعميلك اليوم.', en: 'Invoices are here: send your first one today.' },
  opens: '/app/invoices',
  ends_at: null,
}
export const plain: Announcement = { id: ids.work, text: { ar: 'صيانة يوم الجمعة من 02:00 إلى 03:00', en: 'Work on the app on Friday from 02:00 to 03:00' }, opens: null, ends_at: null }

const base: AdminAnnouncement = {
  id: '',
  text_ar: null,
  text_en: null,
  audience: 'all',
  opens: null,
  starts_at: null,
  ends_at: null,
  is_published: false,
  published_at: null,
  state: 'draft',
  seen: 0,
  closed: 0,
  created_at: '2026-12-31T08:00:00Z',
}

/** The panel's list, on 31 December 2026 at 15:00 UTC. */
export const announcements: AdminAnnouncement[] = [
  { ...base, id: ids.draft, text_ar: 'التقارير أسرع الآن', opens: '/app/old-reports' },
  { ...base, id: ids.planned, text_ar: current.text.ar, text_en: current.text.en, audience: 'freelance', opens: '/app/invoices', starts_at: '2027-01-01T07:00:00Z', ends_at: '2027-01-08T07:00:00Z', is_published: true, published_at: '2026-12-31T12:00:00Z', state: 'planned' },
  { ...base, id: ids.work, text_ar: plain.text.ar, text_en: plain.text.en, starts_at: '2026-12-30T10:00:20Z', ends_at: '2027-01-01T01:00:00Z', is_published: true, published_at: '2026-12-30T09:00:00Z', state: 'showing', seen: 388, closed: 12 },
  { ...base, id: ids.salary, text_ar: 'الراتب والإيجار المتكرر', text_en: 'Repeating salary and rent', starts_at: '2026-12-24T07:00:00Z', ends_at: '2026-12-30T07:00:00Z', is_published: true, published_at: '2026-12-23T12:00:00Z', state: 'ended', seen: 704, closed: 512 },
]
