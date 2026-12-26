import type { ApiData, ModuleSwitchResult } from '~/types/api'
import type { Account, AccountChanges, AccountInput, AccountPage, AccountTotals } from '../types/accounts'

// One load per workspace at a time; a second caller waits for the first.
let inFlight: { workspaceId: string; request: Promise<void> } | null = null
// Only the newest load may write: an older answer can predate a change.
let latest = 0
// Counts the changes of user and workspace. The next user can open the same workspace, so its id alone does not tell.
let era = 0
// Balances move with everything other members record: a list older than this is asked for again.
const FRESH_FOR = 60_000

const useAccountsState = () => ({
  list: useState<Account[] | null>('accounts:list', () => null),
  totals: useState<AccountTotals | null>('accounts:totals', () => null),
  failure: useState<unknown>('accounts:failure', () => null),
  loadedAt: useState<number>('accounts:loaded-at', () => 0),
  switchedOn: useState<string[]>('accounts:switched-on', () => []),
})

/** What empties the shared list, for registerStateReset() in the layer's plugin. */
export function useAccountsReset(): () => void {
  const { list, totals, failure, switchedOn } = useAccountsState()
  return () => {
    era += 1
    latest += 1
    inFlight = null
    list.value = null
    totals.value = null
    failure.value = null
    switchedOn.value = []
  }
}

/**
 * The accounts the member may see and what the ones in use come to (GET /accounts), loaded once, shared by every screen
 * and picker, and emptied when the workspace or the user changes.
 *
 *   const accounts = useAccounts()
 *   onMounted(accounts.load)            // nothing to do when they are there; refresh() asks the API again
 *   accounts.list.value                 // null until loaded, archived ones included, in their order
 *   accounts.active.value               // the ones in use
 *   accounts.find(row.account_id)       // the account of a record: its name, currency and balance
 *   accounts.totals.value               // in the base currency, from the API: never add balances up yourself
 *   accounts.hasTotal.value             // false when nothing could be converted: `totals` is no figure then
 *   accounts.balancesChanged()          // after your layer posted, changed or deleted something in an account
 *
 * Every change of an account goes through here, so the list everybody shows is never stale. One that fails throws the
 * ApiError; when that one isAnswerLost(), the change may have been made all the same.
 */
export function useAccounts() {
  const api = useWorkspaceApi()
  const { currentId } = useWorkspaces()
  const { can, refresh: refreshCapabilities } = useCapabilities()
  const { list, totals, failure, loadedAt, switchedOn } = useAccountsState()

  const canView = computed(() => can('accounts.view'))
  const canCreate = computed(() => can('accounts.create'))
  /** Why there is nothing to show. */
  const error = computed(() => (list.value ? null : failure.value))
  /** The list on screen could not be brought up to date: say so beside it. */
  const isBehind = computed(() => !!list.value && !!failure.value)
  const pending = computed(() => canView.value && !list.value && !failure.value)
  const active = computed(() => (list.value ?? []).filter((account) => !account.is_archived))
  /** None of the accounts in use could be converted, so `totals` says nothing: show no figure. */
  const hasTotal = computed(() => !!totals.value && (!totals.value.missing_currencies.length || active.value.some((account) => !totals.value!.missing_currencies.includes(account.currency))))
  const archived = computed(() => (list.value ?? []).filter((account) => account.is_archived))
  const byId = computed(() => new Map((list.value ?? []).map((account) => [account.id, account])))
  const find = (id: string | null | undefined): Account | null => (id ? (byId.value.get(id) ?? null) : null)

  /** Whether the user and the workspace are still the ones of now, for what follows an answer: a message, a page. */
  function here(): () => boolean {
    const [asOf, workspaceId] = [era, currentId.value]
    return () => asOf === era && currentId.value === workspaceId
  }

  /** Every page of the accounts in use, or of the archive. */
  async function pages(isArchived: boolean, workspaceId: string, current: () => boolean): Promise<{ accounts: Account[]; totals: AccountTotals }> {
    const page = (cursor: string | null) => api.get<AccountPage>('/accounts', { workspaceId, query: { cursor, limit: 100, filter: { is_archived: isArchived } } })
    let { data, meta } = await page(null)
    // The totals are of all of them on every page.
    const { totals } = meta
    const accounts = [...data]
    while (meta.next_cursor && current()) {
      ;({ data, meta } = await page(meta.next_cursor))
      accounts.push(...data)
    }
    return { accounts, totals }
  }

  /** Asks the API again. Does not throw: `error` and `isBehind` tell. */
  function refresh(): Promise<void> {
    const workspaceId = currentId.value
    if (!workspaceId || !canView.value) return Promise.resolve()
    const call = ++latest
    const same = here()
    const current = () => call === latest && same()
    const request = Promise.all([pages(false, workspaceId, current), pages(true, workspaceId, current)])
      .then(([inUse, away]) => {
        if (!current()) return
        // One that was archived in between is in both answers.
        list.value = orderAccounts([...new Map([...inUse.accounts, ...away.accounts].map((account) => [account.id, account])).values()])
        totals.value = inUse.totals
        failure.value = null
        loadedAt.value = Date.now()
      })
      .catch((cause: unknown) => {
        if (!current()) return
        // The role changed: what was loaded before must not stay either.
        if (isApiError(cause) && cause.status === 403) list.value = totals.value = null
        failure.value = cause
      })
      .finally(() => {
        if (inFlight?.request === request) inFlight = null
      })
    // Behind a list that is shown, the last failure stays until there is an answer.
    if (!list.value) failure.value = null
    inFlight = { workspaceId, request }
    return request
  }

  function load(): Promise<void> {
    if (list.value) return Promise.resolve()
    return inFlight && inFlight.workspaceId === currentId.value ? inFlight.request : refresh()
  }

  /** Loads the list, or a newer one behind the one that is shown when that was loaded a while ago or is behind. */
  function freshen(): Promise<void> {
    if (list.value && !inFlight && (failure.value || Date.now() - loadedAt.value >= FRESH_FOR)) return refresh()
    return load()
  }

  /** Waits for the newest list, also when another load overtakes this one. False when none came: what is there may be old. */
  async function isNewest(): Promise<boolean> {
    await refresh()
    while (inFlight) await inFlight.request
    return !!list.value && !failure.value
  }

  /** For other layers, after something they did moved a balance. Asks for nothing when nobody has the list. */
  function balancesChanged(): Promise<void> {
    return list.value || inFlight ? refresh() : Promise.resolve()
  }

  /** Puts an account into the list, in place of what it has of it. */
  function put(account: Account): void {
    list.value = orderAccounts([...(list.value ?? []).filter((item) => item.id !== account.id), account])
  }

  /**
   * Sends a change, shows it at once and then asks for the list again: the totals follow, and so can the order.
   * When its answer gets lost, `made` looks in the newest list whether it was made after all; if so, it is a success.
   */
  async function change<T>(send: (options: { workspaceId: string | null }) => Promise<T>, apply: (result: T) => void, made?: () => T | null): Promise<T> {
    const same = here()
    try {
      const result = await send({ workspaceId: currentId.value })
      if (same()) {
        if (list.value) apply(result)
        void refresh()
      }
      return result
    } catch (cause) {
      // Gone, refused because of its state or of new rights, or made without us hearing of it: the list is behind.
      const behind = isAnswerLost(cause) || (isApiError(cause) && [403, 404, 409].includes(cause.status))
      if (!behind || !same()) throw cause
      if (!isAnswerLost(cause) || !made) void refresh()
      else if ((await isNewest()) && same()) {
        const result = made()
        if (result !== null) return result
      }
      throw cause
    }
  }

  /** What it switched on for the workspace is in `switchedOn`, for <AccountModulesNotice>. */
  async function create(input: AccountInput): Promise<Account> {
    const same = here()
    const { data, meta } = await change(
      async (options) => {
        const answer = await api.post<{ data: Account; meta: { modules_enabled: string[] } }>('/accounts', input, options)
        return { data: answer.data, meta: answer.meta }
      },
      (answer) => put(answer.data),
    )
    if (same() && meta.modules_enabled.length) {
      switchedOn.value = meta.modules_enabled
      // Navigation, widgets and quick actions follow the modules.
      void refreshCapabilities({ fresh: true })
    }
    return data
  }

  /** The account, when it is as it was wanted. */
  const ifSo = (id: string, isSo: (account: Account) => boolean) => (): Account | null => {
    const account = find(id)
    return account && isSo(account) ? account : null
  }

  const update = (id: string, input: Partial<AccountChanges>): Promise<Account> =>
    change(async (options) => (await api.patch<ApiData<Account>>(`/accounts/${id}`, input, options)).data, put, ifSo(id, (account) => isAsWanted(account, input)))

  const archive = (id: string): Promise<Account> =>
    change(async (options) => (await api.post<ApiData<Account>>(`/accounts/${id}/archive`, undefined, options)).data, put, ifSo(id, (account) => account.is_archived))

  const restore = (id: string): Promise<Account> =>
    change(async (options) => (await api.patch<ApiData<Account>>(`/accounts/${id}`, { is_archived: false }, options)).data, put, ifSo(id, (account) => !account.is_archived))

  /** One that is gone already is a success: that is what was wanted. */
  async function remove(id: string): Promise<void> {
    await change(
      async (options) => {
        await api.delete(`/accounts/${id}`, options).catch((cause: unknown) => {
          if (!isApiError(cause) || cause.status !== 404) throw cause
        })
        return true
      },
      () => {
        list.value = (list.value ?? []).filter((account) => account.id !== id)
      },
      () => (find(id) ? null : true),
    )
  }

  /** Switches off again what a new account switched on. The account stays. */
  async function undoSwitchOn(): Promise<void> {
    const same = here()
    const workspaceId = currentId.value
    try {
      for (const key of [...switchedOn.value].reverse()) {
        await api.patch<ModuleSwitchResult>(`/modules/${encodeURIComponent(key)}`, { enabled: false }, { workspaceId })
        if (!same()) return
        switchedOn.value = switchedOn.value.filter((item) => item !== key)
      }
    } finally {
      if (same()) void refreshCapabilities({ fresh: true })
    }
  }

  return { list, active, archived, totals, hasTotal, error, failure, isBehind, pending, canView, canCreate, switchedOn, here, find, load, freshen, refresh, balancesChanged, create, update, archive, restore, remove, undoSwitchOn }
}
