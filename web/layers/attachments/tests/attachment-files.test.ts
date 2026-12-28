import { describe, expect, it } from 'vitest'
import { attachmentAccept, downloadName, fileProblem, maxAttachmentBytes } from '../app/utils/attachment-files'

const file = (name: string, type: string, size = 10): File => {
  const made = new File(['x'], name, { type })
  Object.defineProperty(made, 'size', { value: size })
  return made
}

describe('files', () => {
  it.each([
    ['photo.jpg', 'image/jpeg'],
    ['IMG_1.HEIC', ''],
    ['list.csv', 'application/vnd.ms-excel'],
    ['scan', 'application/pdf'],
    ['notes.log', ''],
    ['notes.md', 'text/markdown'],
  ])('%s (%s) is worth sending', (name, type) => {
    expect(fileProblem(file(name, type))).toBeNull()
  })

  it.each([
    ['clip.mp4', 'video/mp4'],
    ['anim.gif', 'image/gif'],
    ['old.doc', 'application/msword'],
    ['macros.xlsm', 'application/vnd.ms-excel.sheet.macroenabled.12'],
  ])('%s is not', (name, type) => {
    expect(fileProblem(file(name, type))).toBe('type')
  })

  it('has a size: more than nothing, up to the limit', () => {
    expect(fileProblem(file('a.pdf', 'application/pdf', 0))).toBe('empty')
    expect(fileProblem(file('a.pdf', 'application/pdf', maxAttachmentBytes))).toBeNull()
    expect(fileProblem(file('a.pdf', 'application/pdf', maxAttachmentBytes + 1))).toBe('too_large')
  })

  it('is saved under the ending of its real type', () => {
    expect(downloadName('Receipt.JPEG', 'image/jpeg')).toBe('Receipt.JPEG')
    expect(downloadName('page.html', 'text/plain')).toBe('page.html.txt')
    expect(downloadName('عقد', 'application/pdf')).toBe('عقد.pdf')
  })

  // An iPhone would send the original when HEIC is named by its type.
  it('leaves HEIC photos to be turned into JPEG by the phone', () => {
    expect(attachmentAccept).toMatch(/^image\/\*,/)
    expect(attachmentAccept).not.toContain('image/heic')
  })
})
