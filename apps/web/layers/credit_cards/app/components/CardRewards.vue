<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { Card, CardReward } from '../types/cards'

// What a card gave back, as somebody wrote it down. It moves no money: cashback that arrives is an income of its own.
const props = defineProps<{ card: Card }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const toasts = useToasts()
const stillHere = useStillHere()
const { counted, shortDay, money } = useCardText()

const path = `/accounts/${props.card.account.id}/rewards`
const kind = computed(() => (props.card.settings!.reward_type === 'points' ? 'points' : 'cashback'))
const list = withQuietReload(useCursorList<CardReward>((cursor) => api.get<ApiPage<CardReward>>(path, { query: { cursor, limit: 5 } })))
const valueOf = (reward: CardReward): string => (reward.kind === 'points' ? counted('cards.rewards.points', reward.value) : money({ amount: reward.value, currency: props.card.account.currency }))

const addOpen = ref(false)
watch(addOpen, (isOpen) => !isOpen && void keepFocusOn('[data-testid="reward-add"]'))
async function onAdded(): Promise<void> {
  addOpen.value = false
  toasts.success(t('cards.rewards.added'))
  await list.reloadQuietly()
}

const removeOpen = ref(false)
const removing = useFormSubmit()
const chosen = shallowRef<CardReward | null>(null)
let giveBack: (() => Promise<void>) | null = null
function ask(reward: CardReward): void {
  chosen.value = reward
  giveBack = rowPlace('data-reward-id', reward.id, '[data-testid="reward-add"]')
  removing.clear()
  removeOpen.value = true
}
watch(removeOpen, (isOpen) => !isOpen && void giveBack?.())
async function remove(): Promise<void> {
  const reward = chosen.value!
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(`${path}/${reward.id}`)
    } catch (cause) {
      // Somebody else removed it: that is what was wanted.
      if (isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await list.reloadQuietly()
        if (isAnswerLost(cause) && !list.error.value && !list.items.value.some((one) => one.id === reward.id)) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  await list.reloadQuietly()
  removeOpen.value = false
  toasts.success(t('cards.rewards.removed'))
}
</script>

<template>
  <UiCard :title="t(`cards.rewards.title.${kind}`)" data-testid="card-rewards">
    <template v-if="card.can.update" #action>
      <UiButton variant="secondary" size="sm" icon="plus" data-testid="reward-add" @click="addOpen = true">{{ t('cards.rewards.add') }}</UiButton>
    </template>
    <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" :empty-message="t('cards.rewards.empty')" @retry="list.reload()">
      <UiList>
        <UiListRow v-for="reward in list.items.value" :key="reward.id" :title="valueOf(reward)" :data-reward-id="reward.id">
          <template #caption>{{ shortDay(reward.earned_on) }}<template v-if="reward.note"> · <bdi>{{ reward.note }}</bdi></template></template>
          <template v-if="card.can.update" #end>
            <UiButton variant="secondary" size="sm" :aria-label="t('cards.rewards.remove_this', { what: valueOf(reward) })" data-testid="reward-remove" @click="ask(reward)">{{ t('cards.rewards.remove') }}</UiButton>
          </template>
        </UiListRow>
      </UiList>
      <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
    </UiAsync>
    <CardRewardDialog v-model:open="addOpen" :account-id="card.account.id" :currency="card.account.currency" :kind="kind" @added="onAdded" @unsure="list.reloadQuietly()" />
    <UiConfirmDialog v-model:open="removeOpen" :title="t('cards.rewards.remove_title')" :message="t('cards.rewards.remove_text')" :confirm-label="t('cards.rewards.remove')" danger :pending="removing.pending.value" :error="removing.error.value" @confirm="remove" />
  </UiCard>
</template>
