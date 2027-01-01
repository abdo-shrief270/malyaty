export default defineNuxtPlugin(() => {
  registerNav({ cards: { label: 'cards.title' } })
  registerWidgets({ card_due: defineAsyncComponent(() => import('../components/CardDueWidget.vue')) })
})
