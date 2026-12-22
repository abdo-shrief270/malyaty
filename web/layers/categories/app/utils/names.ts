// Comparing names the way the API compares tag names (Tag::keyOf, contracts/openapi/categories.yaml, createTag), so
// that "اكل" finds "أكل" and nobody is offered to add a tag that is there already. The API has the last word.

// Marks on their own are what these look for.
/* eslint-disable no-misleading-character-class */
const INVISIBLE = /[\u00AD\u034F\u061C\u180E\u200B\u200C\u200E\u200F\u202A-\u202E\u2060-\u2064\u2066-\u206F\uFE00-\uFE0F\uFEFF]/gu
const TASHKEEL = /[\u0610-\u061A\u0640\u064B-\u065F\u0670\u06D6-\u06DC\u06DF-\u06E4\u06E7\u06E8\u06EA-\u06ED]/gu
/* eslint-enable no-misleading-character-class */
const ALIKE: Record<string, string> = { أ: 'ا', إ: 'ا', آ: 'ا', ٱ: 'ا', ى: 'ي', ة: 'ه' }

/** Two names with the same key are one name. */
export function nameKey(name: string): string {
  return name
    .normalize('NFKC')
    .toLowerCase()
    .replace(INVISIBLE, '')
    .replace(TASHKEEL, '')
    .replace(/[أإآٱىة]/gu, (letter) => ALIKE[letter] ?? letter)
    .replace(/[٠-٩]/gu, (digit) => String(digit.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/gu, (digit) => String(digit.charCodeAt(0) - 0x06f0))
    .replace(/\s+/gu, ' ')
    .trim()
}

/** For looking something up: also without the accents of Latin letters, so "cafe" finds "Cafés". */
export function searchKey(text: string): string {
  return nameKey(text).normalize('NFD').replace(/\p{M}/gu, '')
}
