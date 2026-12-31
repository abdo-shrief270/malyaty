<script setup lang="ts">
// The impersonation banner: while support staff is acting as a user, a bar nobody can miss stays at the top of
// every screen with who is being viewed, the time left and an "End" button. When the time runs out it says so
// and offers the way back to the admin panel. All of it comes from useImpersonation(); any layout can render it.
const { t } = useI18n()
const impersonation = useImpersonation()
const describe = useApiErrorMessage()

const ending = ref(false)
const error = ref<string | null>(null)
let timer: number | undefined

const visible = computed(() => impersonation.state.value.active || impersonation.state.value.expired)
// No time at zero: until the API says that it is over, it is this computer's clock that is wrong.
const timeLeft = computed(() => (impersonation.secondsLeft.value ? formatDuration(impersonation.secondsLeft.value) : null))

async function run(action: () => Promise<void>): Promise<void> {
  ending.value = true
  error.value = null
  try {
    await action()
  } catch (cause) {
    error.value = describe(cause)
  } finally {
    ending.value = false
  }
}

onMounted(() => {
  timer = window.setInterval(() => {
    impersonation.now.value = Date.now()
    if (impersonation.secondsLeft.value === 0) impersonation.askWhetherOver()
  }, 1000)
})
onBeforeUnmount(() => window.clearInterval(timer))
</script>

<template>
  <div
    v-if="visible"
    role="region"
    :aria-label="t('impersonation.label')"
    class="sticky top-0 z-40 flex flex-wrap items-center gap-x-4 gap-y-2 bg-attention px-5 py-3 text-white lg:px-8"
    data-testid="impersonation-banner"
  >
    <UiIcon name="shield-check" :size="24" />
    <template v-if="impersonation.state.value.expired">
      <div class="min-w-0 flex-1">
        <p class="text-body font-bold" role="alert">{{ t('impersonation.expired') }}</p>
        <p v-if="error" role="alert" class="text-caption font-bold">{{ error }}</p>
      </div>
      <button
        type="button"
        class="touch-area inline-flex min-h-[34px] items-center rounded-full bg-white px-3.5 text-button text-attention focus-visible:outline-white disabled:opacity-60"
        :disabled="ending"
        :aria-busy="ending || undefined"
        data-testid="impersonation-leave"
        @click="run(impersonation.leave)"
      >
        {{ t('impersonation.back_to_admin') }}
      </button>
    </template>
    <template v-else>
      <div class="min-w-0 flex-1">
        <p class="text-body font-bold">
          <template v-if="impersonation.state.value.info">{{ t('impersonation.viewing', { name: impersonation.state.value.info.user.name, email: impersonation.state.value.info.user.email }) }}</template>
          <template v-else>{{ t('impersonation.viewing_unknown') }}</template>
        </p>
        <p class="text-caption">
          <template v-if="impersonation.state.value.info">{{ t('impersonation.by', { admin: impersonation.state.value.info.admin.name }) }} · </template>
          <template v-if="timeLeft">
            {{ t('impersonation.time_left') }}
            <span class="ltr-run font-bold tabular-nums" role="timer" data-testid="impersonation-time">{{ timeLeft }}</span>
          </template>
        </p>
        <p v-if="error" role="alert" class="text-caption font-bold">{{ error }}</p>
      </div>
      <button
        type="button"
        class="touch-area inline-flex min-h-[34px] items-center rounded-full bg-white px-3.5 text-button text-attention focus-visible:outline-white disabled:opacity-60"
        :disabled="ending"
        :aria-busy="ending || undefined"
        data-testid="impersonation-end"
        @click="run(impersonation.end)"
      >
        {{ t('impersonation.end') }}
      </button>
    </template>
  </div>
</template>
