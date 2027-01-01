import type { AdminSection } from '#layers/admin/app/types/admin'

/**
 * Which parts of the panel this admin may see, and which of them can be opened. The API lists the sections; the page of
 * one may come with a later build, and until then nothing links to it.
 */
export function useAdminSections() {
  const access = useAdminAccess()
  const router = useRouter()
  const localePath = useLocalePath()

  /** The API sends it: what belongs to it may be asked for and shown. */
  const has = (section: AdminSection): boolean => access.session.value?.sections.includes(section) ?? false
  // Arabic has no prefix, and every page is there in both languages.
  const isBuilt = (path: string): boolean => router.resolve(path).matched.length > 0

  /** The address of a section, or of a page below it, with its language prefix; null when nothing may link there. */
  function linkTo(section: AdminSection, below = ''): string | null {
    const path = `${ADMIN_SECTION_PATHS[section]}${below}`
    return has(section) && isBuilt(path) ? localePath(path) : null
  }

  return { has, linkTo }
}
