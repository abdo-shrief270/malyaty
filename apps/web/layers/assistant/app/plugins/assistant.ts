import { ArrowLeftRight, CalendarClock, Clock, Flag, FolderKanban, HandCoins, List, Mail, MessageCircle, Pencil, Scale, Send, SkipForward, Trash2, UserPlus } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  // The icons the cards of the API name, beside those of the shell.
  registerIcons({
    'arrow-left-right': ArrowLeftRight,
    'calendar-clock': CalendarClock,
    clock: Clock,
    flag: Flag,
    'folder-kanban': FolderKanban,
    'hand-coins': HandCoins,
    list: List,
    mail: Mail,
    'message-circle': MessageCircle,
    pencil: Pencil,
    scale: Scale,
    send: Send,
    'skip-forward': SkipForward,
    'trash-2': Trash2,
    'user-plus': UserPlus,
  })
  registerNav({ assistant: { label: 'assistant.title' } })
  registerWidgets({
    ask_assistant: defineAsyncComponent(() => import('../components/AskAssistantWidget.vue')),
    month_insight: defineAsyncComponent(() => import('../components/MonthInsightWidget.vue')),
  })
  const draft = useAssistantDraft()
  registerStateReset(() => (draft.value = null))
})
