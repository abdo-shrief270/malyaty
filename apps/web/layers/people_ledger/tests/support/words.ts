/** The words of an element as somebody reads them: one space between what stands apart, and no direction marks. */
export function wordsOf(element: Element): string {
  const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT)
  const texts: string[] = []
  while (walker.nextNode()) texts.push(walker.currentNode.textContent ?? '')
  return texts.join(' ').replace(/[\u2066-\u2069]/g, '').replace(/\s+/g, ' ').trim()
}
