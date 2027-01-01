<script setup lang="ts">
import { Activity, Blocks, Building2, History, LayoutDashboard, Mail, Megaphone, MessageSquare, Package, Smartphone, Sparkles, TrendingUp, Users } from '@lucide/vue'
import type { AdminSection } from '#layers/admin/app/types/admin'

// The frame of the super-admin panel, and its door: nothing of the panel, not even its navigation, renders before
// GET /admin/session said that this session may use it (useAdminAccess()). The middleware `auth` has already made
// sure that somebody is signed in.
const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const session = useSession()
const access = useAdminAccess()
const toasts = useToasts()
const describe = useApiErrorMessage()

void access.load()
// The names the buttons of the panel use beside those of the shell.
registerIcons({ mail: Mail })

const icons = {
  growth: TrendingUp,
  feedback: MessageSquare,
  users: Users,
  workspaces: Building2,
  plans: Package,
  modules: Blocks,
  ai: Sparkles,
  announcements: Megaphone,
  system: Activity,
  audit_log: History,
} satisfies Record<AdminSection, unknown>
const { has, linkTo } = useAdminSections()
const groups = computed(() => ADMIN_NAV_GROUPS.map((keys) => keys.flatMap((key) => ({ key, to: linkTo(key) })).filter((entry) => entry.to !== null)))
const outside = computed(() => {
  const section = adminSectionOf(route.path)
  return section !== null && !has(section)
})

// How many messages wait for us, beside their entry. They change on their own pages, so it is asked again after leaving one;
// without an answer there is just no number.
const feedback = useFeedbackSummary()
const countMessages = (): void => {
  if (has('feedback')) void feedback.load().catch(() => undefined)
}
watch(() => access.status.value === 'ready', (ready) => ready && countMessages(), { immediate: true })
watch(() => route.path, (_now, before) => adminSectionOf(before) === 'feedback' && countMessages())
// One digit sits in a circle here, smaller than the pill of the app.
const roundBadge = '[&>span:last-child]:h-5.5 [&>span:last-child]:min-w-5.5 [&>span:last-child]:px-1.5'
const badge = (key: AdminSection): number | null => (key === 'feedback' ? (feedback.summary.value?.waiting ?? null) : null)

const signingOut = ref(false)
async function signOut(): Promise<void> {
  signingOut.value = true
  try {
    await session.logout()
  } catch (cause) {
    toasts.error(describe(cause))
  } finally {
    signingOut.value = false
  }
}

useHead({ meta: [{ name: 'robots', content: 'noindex, nofollow' }] })
</script>

<template>
  <div>
    <ShellFrame v-if="access.status.value === 'ready'">
      <template #brand>
        <ShellLogo :to="localePath('/admin')" />
      </template>

      <template #nav>
        <p class="px-3 text-caption font-semibold text-muted">{{ t('admin.title') }}</p>
        <nav class="flex flex-col divide-y divide-line" :aria-label="t('admin.title')" data-testid="admin-nav">
          <div v-for="(entries, index) in groups" v-show="index === 0 || entries.length" :key="index" class="flex flex-col gap-0.5 py-2 first:pt-0 last:pb-0">
            <ShellNavItem v-if="index === 0" :to="localePath('/admin')" exact :icon="LayoutDashboard" :label="t('admin.nav.overview')" data-nav-key="overview" />
            <ShellNavItem v-for="{ key, to } in entries" :key="key" :to="to!" :icon="icons[key]" :label="t(`admin.nav.${key}`)" :badge="badge(key)" :class="{ [roundBadge]: badge(key) }" :data-nav-key="key" />
          </div>
        </nav>

        <div class="flex flex-col gap-1 border-t border-line pt-3 lg:mt-auto">
          <ShellNavItem :to="localePath('/app')" :icon="Smartphone" :label="t('admin.nav.open_app')" data-nav-key="app" />
          <ShellLocaleSwitcher />
          <div class="flex items-center gap-3 px-3 py-2">
            <UiAvatar :name="session.user.value?.name" size="sm" />
            <div class="min-w-0 flex-1">
              <p class="truncate text-caption font-semibold text-ink" data-testid="user-name">{{ session.user.value?.name }}</p>
              <p class="truncate text-caption text-muted"><span class="ltr-run">{{ session.user.value?.email }}</span></p>
            </div>
          </div>
          <button
            type="button"
            class="flex min-h-11 items-center gap-3 rounded-nav px-3 text-body font-medium text-ink hover:bg-line disabled:opacity-60"
            :disabled="signingOut"
            data-testid="sign-out"
            @click="signOut"
          >
            <UiIcon name="log-out" :size="22" directional class="text-muted" />
            {{ t('auth.sign_out') }}
          </button>
        </div>
      </template>

      <template #banner>
        <ShellImpersonationBanner />
      </template>

      <AdminClosed v-if="outside" status="forbidden" />
      <slot v-else />
    </ShellFrame>

    <!-- Not in the panel (yet): the same narrow frame as the sign-in screens, without a word about what is behind it. -->
    <div v-else class="flex min-h-dvh flex-col">
      <ShellImpersonationBanner />
      <header class="flex items-center justify-between gap-4 px-5 py-4 lg:px-8">
        <ShellLogo :to="localePath('/')" />
        <ShellLocaleSwitcher />
      </header>
      <main id="main" class="flex flex-1 justify-center px-5 pt-6 pb-12 lg:pt-12">
        <div class="w-full max-w-md">
          <UiSkeleton v-if="access.status.value === 'loading'" shape="text" />
          <UiErrorState v-else-if="access.status.value === 'error'" :error="access.error.value" @retry="access.load()" />
          <AdminClosed v-else :status="access.status.value" @retry="access.load()" />
        </div>
      </main>
    </div>

    <AdminSecondFactorDialog />
    <UiToasts />
  </div>
</template>
