import { ChevronRight, Clock, Ellipsis, FilePlus, Flag, Image, Pencil, Send } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ 'chevron-right': ChevronRight, clock: Clock, ellipsis: Ellipsis, 'file-plus': FilePlus, flag: Flag, image: Image, pencil: Pencil, send: Send })
  registerNav({ invoices: { label: 'invoices.title' } })
  registerWidgets({ invoices_unpaid: defineAsyncComponent(() => import('../components/InvoicesWidget.vue')) })
  registerQuickActions({ 'invoice.create': { label: 'invoices.quick', icon: 'file-plus', to: '/app/invoices/new' } })
  registerSettingsSections([{ key: 'invoices', group: 'workspace', label: 'invoices.details.title', to: '/app/settings/invoices', permission: 'invoicing.view', order: 90 }])
})
