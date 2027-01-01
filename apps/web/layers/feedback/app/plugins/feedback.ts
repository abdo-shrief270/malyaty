import { Send, ThumbsUp } from '@lucide/vue'

export default defineNuxtPlugin((nuxtApp) => {
  registerIcons({ send: Send, 'thumbs-up': ThumbsUp })
  registerSettingsSections([{ key: 'feedback', group: 'account', label: 'feedback.title', to: '/app/settings/feedback', order: 60 }])

  const origin = useFeedbackOriginKeeper()
  nuxtApp.$router.afterEach((to, from) => origin.note(to.path, from.path))
  registerStateReset(origin.forget)
})
