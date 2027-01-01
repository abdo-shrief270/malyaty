/**
 * The pages of the app that an announcement may open: the navigation, by the keys of the API's manifests (`nav` in
 * `module.php`), which name them. The app's start page is not one: the contract takes only what is below it.
 */
export const ANNOUNCEMENT_PAGES: readonly { key: string; path: string }[] = [
  { key: 'transactions', path: '/app/transactions' },
  { key: 'assistant', path: '/app/assistant' },
  { key: 'scheduled', path: '/app/scheduled' },
  { key: 'calendar', path: '/app/calendar' },
  { key: 'forecast', path: '/app/ahead' },
  { key: 'budgets', path: '/app/budgets' },
  { key: 'goals', path: '/app/goals' },
  { key: 'invoices', path: '/app/invoices' },
  { key: 'projects', path: '/app/projects' },
  { key: 'time', path: '/app/time' },
  { key: 'cards', path: '/app/cards' },
  { key: 'cost_centers', path: '/app/assets' },
  { key: 'holdings', path: '/app/worth' },
  { key: 'zakat', path: '/app/zakat' },
  { key: 'debts', path: '/app/debts' },
  { key: 'accounts', path: '/app/accounts' },
  { key: 'people', path: '/app/people' },
  { key: 'shared_expenses', path: '/app/shared-expenses' },
  { key: 'branches', path: '/app/branches' },
  { key: 'departments', path: '/app/departments' },
  { key: 'contacts', path: '/app/contacts' },
  { key: 'dues', path: '/app/dues' },
  { key: 'reports', path: '/app/reports' },
]

/** The one of them that a path is, or is below. */
export const announcementPageOf = (path: string) => ANNOUNCEMENT_PAGES.find((page) => path === page.path || path.startsWith(`${page.path}/`))
