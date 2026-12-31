import { Clock, FilePlus, Flag, Pencil } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ clock: Clock, 'file-plus': FilePlus, flag: Flag, pencil: Pencil })
  registerNav({ projects: { label: 'projects.title' } })
  registerWidgets({ projects_active: defineAsyncComponent(() => import('../components/ProjectsWidget.vue')) })
  registerStateReset(useProjectModulesReset())
})
