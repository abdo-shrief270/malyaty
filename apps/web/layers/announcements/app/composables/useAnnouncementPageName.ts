/** What a page is called in the navigation of the app, when it is one of ANNOUNCEMENT_PAGES and this build has it. */
export function useAnnouncementPageName() {
  const { t, te } = useI18n()
  const router = useRouter()

  return (path: string): string | null => {
    const page = ANNOUNCEMENT_PAGES.find((known) => known.path === path)
    if (!page || !router.resolve(path).matched.length) return null
    const label = navDefinition(page.key)?.label ?? `nav.${page.key}`
    return te(label) ? t(label) : null
  }
}
