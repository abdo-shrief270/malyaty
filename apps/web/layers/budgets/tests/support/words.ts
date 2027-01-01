/** The words on screen, with a space between two parts of the page: `Groceries EGP 2,800 left`. */
export function wordsOf({ element }: { element: Element }): string {
  const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT)
  const words: string[] = []
  while (walker.nextNode()) words.push(walker.currentNode.textContent ?? '')
  return words.join(' ').replace(/[\u2066-\u2069]/g, '').replace(/[\s\u00a0]+/g, ' ').trim()
}
