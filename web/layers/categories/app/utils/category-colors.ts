// The colours a category can have: the ones of the API's default categories (DefaultCategories.php). Each stands out
// on `ground` and on `surface` (tests/icons-and-colors.test.ts). They are data the person chooses and the API stores,
// not design tokens, and appear only as icon tints and small dots (docs/06 section 2).
// Every key has a label in `categories.colors.<key>`.
export const categoryColors: { key: string; value: string }[] = [
  { key: 'blue', value: '#1D55E8' },
  { key: 'cyan', value: '#0E7490' },
  { key: 'teal', value: '#0F766E' },
  { key: 'green', value: '#0B6B45' },
  { key: 'amber', value: '#A16207' },
  { key: 'brown', value: '#8A4B00' },
  { key: 'orange', value: '#C2410C' },
  { key: 'red', value: '#B3261E' },
  { key: 'pink', value: '#BE185D' },
  { key: 'purple', value: '#7C3AED' },
  { key: 'indigo', value: '#4338CA' },
  { key: 'grey', value: '#525E76' },
]
