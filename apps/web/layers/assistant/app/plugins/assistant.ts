import {
  Archive, ArrowLeftRight, CalendarClock, CalendarDays, Car, ChartPie, Clock, Droplet, FlaskConical, Flag, FolderKanban, Fuel, Gem, Gift, HandCoins, Handshake, HeartHandshake, House, IdCard, List,
  Mail, MailOpen, MessageCircle, Package, Pencil, Percent, Scale, Send, SkipForward, Split, Target, Trash2, UserPlus, UsersRound, Wrench,
} from '@lucide/vue'

export default defineNuxtPlugin(() => {
  // The icons the cards of the API name, beside those of the shell.
  registerIcons({
    archive: Archive,
    'arrow-left-right': ArrowLeftRight,
    'calendar-clock': CalendarClock,
    'calendar-days': CalendarDays,
    car: Car,
    'chart-pie': ChartPie,
    clock: Clock,
    droplet: Droplet,
    flag: Flag,
    'flask-conical': FlaskConical,
    'folder-kanban': FolderKanban,
    fuel: Fuel,
    gem: Gem,
    gift: Gift,
    'hand-coins': HandCoins,
    handshake: Handshake,
    'heart-handshake': HeartHandshake,
    house: House,
    'id-card': IdCard,
    list: List,
    mail: Mail,
    'mail-open': MailOpen,
    'message-circle': MessageCircle,
    package: Package,
    pencil: Pencil,
    percent: Percent,
    scale: Scale,
    send: Send,
    'skip-forward': SkipForward,
    split: Split,
    target: Target,
    'trash-2': Trash2,
    'user-plus': UserPlus,
    'users-round': UsersRound,
    wrench: Wrench,
  })
  registerNav({ assistant: { label: 'assistant.title' } })
  registerWidgets({
    ask_assistant: defineAsyncComponent(() => import('../components/AskAssistantWidget.vue')),
    month_insight: defineAsyncComponent(() => import('../components/MonthInsightWidget.vue')),
  })
  const draft = useAssistantDraft()
  registerStateReset(() => (draft.value = null))
})
