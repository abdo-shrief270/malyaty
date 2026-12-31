import { ArrowLeftRight, CalendarClock, HandCoins, List, MessageCircle, Pencil, SkipForward, Trash2, UserPlus } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  // The icons the cards of the API name, beside those of the shell.
  registerIcons({
    'arrow-left-right': ArrowLeftRight,
    'calendar-clock': CalendarClock,
    'hand-coins': HandCoins,
    list: List,
    'message-circle': MessageCircle,
    pencil: Pencil,
    'skip-forward': SkipForward,
    'trash-2': Trash2,
    'user-plus': UserPlus,
  })
  registerNav({ assistant: { label: 'assistant.title' } })
  registerWidgets({ ask_assistant: defineAsyncComponent(() => import('../components/AskAssistantWidget.vue')) })
  const draft = useAssistantDraft()
  registerStateReset(() => (draft.value = null))
})
