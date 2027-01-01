<script setup lang="ts">
// Where a tap on a push leads (server/utils/pwa.ts): `?workspace=&notification=&kind=&id=`. It opens what the notification is
// about, in its workspace, and takes its own place in the history. Nothing in the address is trusted: only a workspace of the
// member opens, and only a page of ours (targetPath()).
const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const toasts = useToasts()
const count = useNotificationCount()
const workspaces = useWorkspaces()

const given = (name: string): string => (typeof route.query[name] === 'string' ? route.query[name] : '')

onMounted(async () => {
  const workspace = given('workspace')
  const notification = given('notification')
  const list = localePath('/app/notifications')
  if (!workspaces.list.value.some(({ id }) => id === workspace)) {
    if (workspace) toasts.push(t('notifications.not_member'), 'attention')
    await navigateTo(list, { replace: true })
    return
  }
  const path = targetPath({ kind: given('kind'), id: given('id') })
  if (notification) {
    void count
      .during(() => api.post(`/notifications/${encodeURIComponent(notification)}/read`, undefined, { workspaceId: workspace }))
      .catch(() => undefined)
      .then(count.ask)
  }
  const to = path ? localePath(path) : list
  if (workspace === workspaces.currentId.value) await navigateTo(to, { replace: true })
  else await workspaces.open(workspace, to)
})
</script>

<template>
  <UiSkeleton shape="card" />
</template>
