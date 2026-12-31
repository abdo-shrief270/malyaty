import { Archive, Pencil, Target } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ archive: Archive, pencil: Pencil, target: Target })
  registerNav({ goals: { label: 'goals.title' } })
  registerWidgets({ goals: defineAsyncComponent(() => import('../components/GoalsWidget.vue')) })
  registerQuickActions({ 'goal.contribution': { label: 'goals.put_aside', icon: 'target', to: '/app/goals?put=1' } })
})
