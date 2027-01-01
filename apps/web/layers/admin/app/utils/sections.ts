import type { AdminSection } from '#layers/admin/app/types/admin'

/**
 * Where each part of the panel lives. Which parts there are is the API's answer (`sections` of GET /admin/session);
 * a section it sends that is not here yet is left out, and one it does not send is neither linked nor opened.
 * The page may be in another layer, or not in this build: useAdminSections() tells.
 */
export const ADMIN_SECTION_PATHS: Record<AdminSection, string> = {
  growth: '/admin/growth',
  feedback: '/admin/feedback',
  users: '/admin/users',
  workspaces: '/admin/workspaces',
  plans: '/admin/plans',
  modules: '/admin/modules',
  ai: '/admin/ai',
  announcements: '/admin/announcements',
  system: '/admin/system',
  audit_log: '/admin/audit-log',
}

/** The navigation under the overview, in groups with a line between them. The overview stands in the first one. */
export const ADMIN_NAV_GROUPS: readonly (readonly AdminSection[])[] = [
  ['growth', 'feedback'],
  ['users', 'workspaces', 'plans', 'modules'],
  ['ai', 'announcements', 'system', 'audit_log'],
]

/** The section a path belongs to, whatever its language prefix; null for the overview. */
export function adminSectionOf(path: string): AdminSection | null {
  const bare = path.replace(/^\/[a-z]{2}(?=\/admin(\/|$))/, '')
  const found = Object.entries(ADMIN_SECTION_PATHS).find(([, base]) => bare === base || bare.startsWith(`${base}/`))
  return (found?.[0] as AdminSection | undefined) ?? null
}
