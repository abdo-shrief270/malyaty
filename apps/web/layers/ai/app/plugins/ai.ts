import { ArrowUp, Camera, ChevronLeft, ChevronRight, MessageCircle, Mic, Square, Undo2 } from '@lucide/vue'

export default defineNuxtPlugin((nuxtApp) => {
  registerIcons({ 'arrow-up': ArrowUp, camera: Camera, 'chevron-left': ChevronLeft, 'chevron-right': ChevronRight, mic: Mic, square: Square, 'message-circle': MessageCircle, 'undo-2': Undo2 })
  registerStateReset(useClaudeReset())

  const claude = useClaude()
  // Also without a workspace, and when the chat is switched off: the agreement can always be taken back.
  registerSettingsSections([{ key: 'claude', group: 'account', label: 'claude.settings.title', to: '/app/settings/claude', order: 50, when: () => claude.isAvailable.value }])
  nuxtApp.$router.afterEach((to) => {
    if (import.meta.client && barePath(to.path).startsWith('/app/settings')) void claude.load()
  })
})
