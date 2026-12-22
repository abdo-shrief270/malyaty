<script setup lang="ts">
import { Blocks, Building2, History, LayoutDashboard, Package, Smartphone, Users } from '@lucide/vue'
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

const icons = { users: Users, workspaces: Building2, plans: Package, modules: Blocks, audit_log: History } satisfies Record<AdminSection, unknown>
const sections = computed(() => (access.session.value?.sections ?? []).filter((key) => key in ADMIN_SECTION_PATHS))
const outside = computed(() => {
  const section = adminSectionOf(route.path)
  return section !== null && !sections.value.includes(section)
})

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
        <nav class="flex flex-col gap-1" :aria-label="t('admin.title')" data-testid="admin-nav">
          <ShellNavItem :to="localePath('/admin')" exact :icon="LayoutDashboard" :label="t('admin.nav.overview')" data-nav-key="overview" />
          <ShellNavItem v-for="key in sections" :key="key" :to="localePath(ADMIN_SECTION_PATHS[key])" :icon="icons[key]" :label="t(`admin.nav.${key}`)" :data-nav-key="key" />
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
