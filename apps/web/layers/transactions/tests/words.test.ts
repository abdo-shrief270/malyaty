import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'

const messages = (language: string) => JSON.parse(readFileSync(new URL(`../i18n/locales/${language}.json`, import.meta.url), 'utf8')) as { transactions: Record<string, unknown> }

describe('the words', () => {
  // Agreed for web and mobile together: change them in both.
  it.each([
    ['only_you', 'Only you see it', 'لا يراه غيرك'],
    ['no_category', 'No category', 'بدون تصنيف'],
    ['templates.own', 'Only for me', 'لي وحدي'],
    ['title', 'Transactions', 'المعاملات'],
    ['widget.title', 'Latest transactions', 'آخر المعاملات'],
    ['widget.all', 'See all', 'عرض الكل'],
    ['totals.income', 'In', 'الداخل'],
    ['totals.expense', 'Out', 'الخارج'],
    ['totals.net', 'Difference', 'الفرق'],
    ['row.to', 'Moved to {name}', 'حُوّل إلى {name}'],
    ['row.from', 'Moved from {name}', 'حُوّل من {name}'],
    ['form.description', 'What was it for?', 'لأي شيء كان؟'],
    ['form.day', 'Date', 'التاريخ'],
    ['form.status.pending_hint', 'It is not in the balance yet.', 'لم تُحسب في الرصيد بعد.'],
    ['done.pending', 'It is not in the balance yet.', 'لم تُحسب في الرصيد بعد.'],
    ['done.approval', 'It waits for approval before it counts.', 'تنتظر الموافقة قبل أن تُحسب.'],
    ['bulk.start', 'Choose several', 'اختر أكثر من واحدة'],
  ])('%s', (key, inEnglish, inArabic) => {
    const read = (language: string): unknown => key.split('.').reduce((at: unknown, part) => (at as Record<string, unknown>)[part], messages(language).transactions)
    expect([read('en'), read('ar')]).toEqual([inEnglish, inArabic])
  })
})
