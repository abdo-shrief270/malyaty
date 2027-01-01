import { Bell, CalendarClock, CheckCheck, FileText, HandCoins, Paperclip } from '@lucide/vue'

export default defineNuxtPlugin((nuxtApp) => {
  // The ones the API names for a notification, whichever layers are there.
  registerIcons({ bell: Bell, 'calendar-clock': CalendarClock, 'check-check': CheckCheck, 'file-text': FileText, 'hand-coins': HandCoins, paperclip: Paperclip })
  // Not suspensible: the page would wait for the bell, and a form on it would ask for the focus before it is in the document.
  registerHeaderActions({ notifications: defineAsyncComponent({ loader: () => import('../components/NotificationsBell.vue'), suspensible: false }) })
  registerStateReset(useNotificationCountReset())
  // Without a workspace there is nothing to be told about.
  const { currentId } = useWorkspaces()
  registerSettingsSections([{ key: 'notifications', group: 'account', label: 'notifications.title', to: '/app/settings/notifications', order: 35, when: () => currentId.value !== null }])

  if (import.meta.server) return
  registerStateReset(usePushReset())
  const push = usePush()
  registerSignOutStep({ before: push.leave, failed: push.stay })
  nuxtApp.$router.afterEach(() => void push.follow())

  // From the service worker (server/utils/pwa.ts).
  navigator.serviceWorker?.addEventListener('message', ({ data }: MessageEvent<{ type?: string; query?: Record<string, string> | null } | null>) => {
    if (data?.type === 'push-changed') void push.sync()
    if (data?.type === 'notification-open') void nuxtApp.$router.push(nuxtApp.$localePath(data.query ? { path: '/app/notifications/open', query: data.query } : '/app/notifications'))
  })
})
