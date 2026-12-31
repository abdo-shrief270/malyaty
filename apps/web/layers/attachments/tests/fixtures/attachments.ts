import type { Attachment } from '#layers/attachments/app/types/attachments'
import * as shell from '../../../../tests/fixtures/data'

// Sample answers of /packages/contracts/openapi/attachments.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jfil${String(n).padStart(20, '0')}`

export const ids = {
  due: '01jdue00000000000000000001',
  photo: id(1),
  invoice: id(2),
  warranty: id(3),
  heic: id(4),
  sheet: id(5),
}

export const allKeys = ['attachments.view', 'attachments.create', 'attachments.delete']

/** Every answer brings another link: `asked` counts them. */
export const link = (own: string, asked = 0): string => `/api/v1/attachments/${own}/download?workspace=${shell.ids.personal}&user=${shell.ids.user}&expires=1798000000&signature=s${asked}`

export const attachment = (own: string, original_name: string, changes: Partial<Attachment> = {}): Attachment => ({
  id: own,
  attachable_type: 'due',
  attachable_id: ids.due,
  kind: 'receipt',
  original_name,
  mime: 'image/jpeg',
  size: 1_258_291,
  expires_on: null,
  uploaded_by: shell.ids.user,
  created_at: '2026-12-20T10:00:00Z',
  download_url: link(own),
  download_url_expires_at: '2026-12-22T10:05:00Z',
  ...changes,
})

export const attachments: Attachment[] = [
  attachment(ids.photo, 'fridge receipt.jpg'),
  attachment(ids.invoice, 'فاتورة الثلاجة.pdf', { kind: 'invoice', mime: 'application/pdf', size: 84_120 }),
  attachment(ids.warranty, 'warranty card.png', { kind: 'warranty', mime: 'image/png', size: 512_000, expires_on: '2027-12-20' }),
  attachment(ids.heic, 'IMG_2041.HEIC', { kind: 'other', mime: 'image/heic', size: 2_400_000 }),
  attachment(ids.sheet, 'payments.xlsx', { kind: 'statement', mime: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', size: 20_480 }),
]
