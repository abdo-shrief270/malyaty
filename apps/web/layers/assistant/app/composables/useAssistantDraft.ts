/** What was written to Claude on another page (the home page), for the chat to send when it opens. */
export const useAssistantDraft = () => useState<string | null>('assistant:draft', () => null)
