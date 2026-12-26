<script setup lang="ts">
import type { Account } from '../types/accounts'

// One account in a list: a link to its page, with its icon, name, what tells it apart, and its balance.
const props = defineProps<{ account: Account }>()

const { t } = useI18n()
const localePath = useLocalePath()

const caption = computed(() => {
  const { holder, institution, last_four: digits, type } = props.account
  const parts = [holder ? t('accounts.balance.held_by', { name: holder.name }) : null, institution, digits ? t('accounts.ends_in', { digits }) : null].filter(Boolean)
  return parts.length ? parts.join(' · ') : t(`accounts.types.${type}`)
})
</script>

<template>
  <li :data-account-id="account.id">
    <NuxtLink :to="localePath(`/app/accounts/${account.id}`)" class="group flex min-h-[68px] flex-wrap items-center gap-x-3 gap-y-1 rounded-nav py-3">
      <span class="flex min-w-0 flex-1 basis-44 items-center gap-3">
        <AccountIcon :type="account.type" />
        <span class="min-w-0 flex-1">
          <span class="block text-row break-words text-ink group-hover:text-primary-strong group-hover:underline">{{ account.name }}</span>
          <span class="block text-caption break-words text-muted">{{ caption }}</span>
          <AccountPrivateMark v-if="account.visibility === 'private'" />
        </span>
      </span>
      <AccountBalance :type="account.type" :balance="account.current_balance" class="ms-auto text-ink" />
    </NuxtLink>
  </li>
</template>
