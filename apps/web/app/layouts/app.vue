<script setup lang="ts">
// The frame of the product under /app (docs/06-design-system.md section 6, "Side navigation").
//
// What the navigation holds comes from `GET /me/capabilities` and nothing else (CLAUDE.md rule 6): `nav` in the
// API's order, and `nav_more` faded under a collapsed "More". The only entries the shell adds are its own pages,
// which exist in every workspace: Home (unless the API's navigation already leads to /app) and Settings.
//
// The pages about the user's own account (isAccountPath()) also open without a workspace, or when it does not load.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const session = useSession()
const workspaces = useWorkspaces()
const impersonation = useImpersonation()
const route = useRoute()
const { status, error, refresh } = useCapabilities()
const nav = useAppNav()
const toasts = useToasts()
const describe = useApiErrorMessage()
const installer = useInstall()
const topLine = topLineComponent()
const paused = usePausedPage()

const moreOpen = ref(false)
const moreId = useId()
const signingOut = ref(false)
const home = computed(() => localePath('/app'))

// After a failed start neither the list nor the capabilities are there: load both.
async function retry(): Promise<void> {
  await workspaces.load(true)
  if (workspaces.current.value) await refresh()
}

// The API names the system roles in the request language.
watch(locale, () => void workspaces.load(true))

const onAccountPage = computed(() => isAccountPath(route.path))
const failure = computed(() => workspaces.error.value ?? error.value)
const nothingLoaded = computed(() => !workspaces.loaded.value || status.value === 'error')
// A failure takes the place of the page only when there is no page to show. Otherwise what is open stays, with
// whatever is being typed in it, under a notice.
const blocked = computed(() => !!failure.value && nothingLoaded.value && !onAccountPage.value)
// Between two workspaces, or before the first answer, no page is on screen: it would belong to neither.
const waiting = computed(() => !onAccountPage.value && (workspaces.moving.value || status.value === 'loading'))

// The last workspace went away while the app was open (closed, or the member was removed).
const homeless = computed(() => workspaces.loaded.value && !workspaces.current.value && !workspaces.moving.value && !onAccountPage.value)
watch(homeless, (value) => {
  if (value) void navigateTo(localePath(welcomePath()))
})

// One reminder at a time: a new account confirms its address first.
const mayInstall = computed(() => barePath(route.path) === '/app' && !!session.user.value?.email_verified && !impersonation.state.value.active)

// `surface`, the colour at the top of this frame on a phone, for the bar with the clock above it.
useHead({ meta: [{ name: 'robots', content: 'noindex, nofollow' }, { name: 'theme-color', content: '#f2f5fa' }] })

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
</script>

<template>
  <div>
    <ShellFrame>
      <template #brand>
        <ShellLogo :to="home" />
      </template>

      <template #actions>
        <component :is="action" v-for="[key, action] in listHeaderActions()" :key="key" />
      </template>

      <template #nav>
        <ShellWorkspaceSwitcher />

        <nav class="flex flex-col gap-1" :aria-label="t('shell.nav_label')" data-testid="app-nav">
          <ShellNavItem v-if="!nav.hasRoute('/app')" :to="home" exact icon-name="home" :label="t('shell.home')" data-nav-key="home" />
          <template v-for="(item, index) in nav.items.value" :key="item.key">
            <p v-if="item.group && item.group !== nav.items.value[index - 1]?.group" class="px-3 pt-3 text-caption text-muted">{{ item.group }}</p>
            <ShellNavItem :to="item.to" :label="item.label" :icon="item.icon" :badge="item.badge" :exact="item.to === home" :data-nav-key="item.key" />
          </template>

          <div v-if="nav.more.value.length" class="pt-2">
            <button
              type="button"
              class="flex min-h-11 w-full items-center gap-3 rounded-nav px-3 text-body font-medium text-muted hover:bg-line"
              :aria-expanded="moreOpen"
              :aria-controls="moreId"
              data-testid="nav-more-toggle"
              @click="moreOpen = !moreOpen"
            >
              <UiIcon name="layout-grid" :size="22" />
              <span class="flex-1 text-start">{{ t('shell.more') }}</span>
              <UiIcon name="chevron-down" :size="20" class="transition-transform motion-reduce:transition-none" :class="{ 'rotate-180': moreOpen }" />
            </button>
            <div v-show="moreOpen" :id="moreId" data-testid="nav-more">
              <p class="px-3 py-1 text-caption text-muted">{{ t('shell.more_hint') }}</p>
              <ShellNavItem
                v-for="item in nav.more.value"
                :key="item.key"
                faded
                :to="localePath({ path: '/app/settings/features', hash: `#module-${item.module}` })"
                :label="item.label"
                :icon="item.icon"
                icon-name="plus"
                :data-nav-key="item.key"
              />
            </div>
          </div>
        </nav>

        <div class="flex flex-col gap-1 border-t border-line pt-3 lg:mt-auto">
          <ShellNavItem :to="localePath('/app/settings')" icon-name="settings" :label="t('shell.settings')" data-nav-key="settings" />
          <ShellLocaleSwitcher />
          <button
            v-if="installer.available.value"
            type="button"
            class="flex min-h-11 items-center gap-3 rounded-nav px-3 text-body font-medium text-ink hover:bg-line"
            data-testid="install-app"
            @click="installer.install"
          >
            <UiIcon name="download" :size="22" class="text-muted" />
            {{ t('install.action') }}
          </button>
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
        <component :is="topLine" v-if="topLine" />
      </template>

      <ShellEmailNotice />
      <ShellInstallNotice v-if="mayInstall" />
      <UiNotice v-if="failure && !blocked && !waiting" kind="attention" :title="nothingLoaded ? undefined : t('shell.refresh_failed')" class="mb-[22px]" data-testid="refresh-notice">
        {{ describe(failure) }}
        <template #action>
          <UiButton variant="secondary" size="sm" data-testid="refresh-retry" @click="retry">{{ t('states.retry') }}</UiButton>
        </template>
      </UiNotice>
      <UiSkeleton v-if="waiting" shape="card" />
      <UiErrorState v-else-if="blocked" :error="failure" @retry="retry" />
      <ShellPausedPage v-else-if="paused.page.value && !paused.keeps.value" :paused="paused.page.value" />
      <template v-else>
        <ShellPausedPage v-if="paused.page.value" :paused="paused.page.value" beside-form />
        <slot />
      </template>
    </ShellFrame>
    <ShellInstallDialog />
    <UiToasts />
  </div>
</template>
