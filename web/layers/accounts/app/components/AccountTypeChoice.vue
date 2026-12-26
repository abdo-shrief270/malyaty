<script setup lang="ts">
import type { AccountType } from '../types/accounts'

// The kind of a new account in plain words, each with its icon. Radio buttons underneath, so the arrow keys work.
const model = defineModel<AccountType | null>({ default: null })

defineProps<{ types: AccountType[]; error?: string | null }>()

const { t } = useI18n()
const id = useId()
</script>

<template>
  <fieldset :aria-describedby="[error ? `${id}-error` : null, `${id}-hint`].filter(Boolean).join(' ')" data-testid="type-choice">
    <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('accounts.form.type') }}</legend>
    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
      <label
        v-for="type in types"
        :key="type"
        class="relative flex min-h-[100px] cursor-pointer flex-col items-center justify-center gap-1 rounded-tile bg-surface px-2 py-3 text-center text-ink hover:bg-line has-checked:bg-primary-soft has-checked:text-primary-strong has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-primary"
      >
        <input v-model="model" type="radio" :name="`${id}-type`" :value="type" :aria-invalid="error ? true : undefined" class="absolute inset-0 cursor-pointer opacity-0" :data-testid="`type-${type}`">
        <UiIcon :name="accountIcon(type)" :size="26" />
        <span class="text-body font-bold break-words">{{ t(`accounts.types.${type}`) }}</span>
        <span class="text-caption break-words" :class="model === type ? '' : 'text-muted'">{{ t(`accounts.type_hints.${type}`) }}</span>
        <UiIcon v-if="model === type" name="circle-check" :size="20" class="absolute end-2 top-2" />
      </label>
    </div>
    <p :id="`${id}-hint`" class="mt-1.5 text-caption text-muted">{{ t('accounts.form.type_hint') }}</p>
    <p v-if="error" :id="`${id}-error`" role="alert" class="mt-1 text-caption font-semibold text-danger">{{ error }}</p>
  </fieldset>
</template>
