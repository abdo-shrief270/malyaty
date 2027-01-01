import { Archive, ArrowLeftRight, CalendarClock, ChartPie, Clock, Flag, FolderKanban, HandCoins, Handshake, List, Mail, MailOpen, MessageCircle, Pencil, Scale, Send, SkipForward, Split, Target, Trash2, UserPlus } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  // The icons the cards of the API name, beside those of the shell.
  registerIcons({
    archive: Archive,
    'arrow-left-right': ArrowLeftRight,
    'calendar-clock': CalendarClock,
    'chart-pie': ChartPie,
    clock: Clock,
    flag: Flag,
    'folder-kanban': FolderKanban,
    'hand-coins': HandCoins,
    handshake: Handshake,
    list: List,
    mail: Mail,
    'mail-open': MailOpen,
    'message-circle': MessageCircle,
    pencil: Pencil,
    scale: Scale,
    send: Send,
    'skip-forward': SkipForward,
    split: Split,
    target: Target,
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
