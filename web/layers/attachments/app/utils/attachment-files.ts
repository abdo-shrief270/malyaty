import type { AttachmentKind, AttachmentMime } from '../types/attachments'

// What the contract says about files (POST /attachments). The checks here spare a person a useless upload; the API
// reads the content and decides.

export const attachmentKinds: AttachmentKind[] = ['receipt', 'invoice', 'contract', 'warranty', 'statement', 'other']

/** Only these end one day; the API raises a reminder before that. */
export const canExpire = (kind: AttachmentKind): boolean => kind === 'warranty' || kind === 'contract'

/** The API's own limit is a setting; its error names the one in force. */
export const maxAttachmentBytes = 10 * 1024 * 1024

const extensions: Record<AttachmentMime, string[]> = {
  'image/jpeg': ['jpg', 'jpeg'],
  'image/png': ['png'],
  'image/webp': ['webp'],
  'image/heic': ['heic'],
  'image/heif': ['heif'],
  'application/pdf': ['pdf'],
  'application/vnd.openxmlformats-officedocument.wordprocessingml.document': ['docx'],
  'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': ['xlsx'],
  'text/csv': ['csv'],
  'text/plain': ['txt'],
}
const known = Object.values(extensions).flat()

const extensionOf = (name: string): string => /\.([^.\s]+)$/.exec(name)?.[1]?.toLowerCase() ?? ''

/**
 * For `<input accept>`. All images rather than the four types: an iPhone then hands over its HEIC photos as JPEG,
 * which every browser can show.
 */
export const attachmentAccept = ['image/*', ...known.map((extension) => `.${extension}`)].join(',')

/** Images an `<img>` shows in every browser. HEIC is not one of them. */
export const isShowableImage = (mime: string): boolean => ['image/jpeg', 'image/png', 'image/webp'].includes(mime)

export type FileProblem = 'empty' | 'too_large' | 'type'

/**
 * Why the API would refuse the file; null when it is worth sending. A file this computer has no type for goes through,
 * and so does any text: the API may well know it.
 */
export function fileProblem(file: File): FileProblem | null {
  const unknown = !file.type || file.type.startsWith('text/')
  if (!unknown && !known.includes(extensionOf(file.name)) && !(file.type in extensions)) return 'type'
  if (file.size === 0) return 'empty'
  return file.size > maxAttachmentBytes ? 'too_large' : null
}

/**
 * The name to save a file under. It ends as the real type does, because that is what a computer goes by: text that
 * came as `page.html` is saved as `page.html.txt`. The API does the same in its own links.
 */
export function downloadName(name: string, mime: AttachmentMime): string {
  const allowed = extensions[mime]
  return allowed.includes(extensionOf(name)) ? name : `${name}.${allowed[0]}`
}

export function fileIcon(mime: string): string {
  if (mime.startsWith('image/')) return 'image'
  return mime === 'text/csv' || mime.includes('spreadsheet') ? 'file-spreadsheet' : 'file-text'
}

/** The i18n key under `attachments.types` for a type in plain words. */
export function fileTypeKey(mime: AttachmentMime): string {
  if (isShowableImage(mime)) return 'image'
  return extensions[mime][0]!
}
