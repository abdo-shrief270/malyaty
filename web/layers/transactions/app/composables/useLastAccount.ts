/**
 * The account somebody recorded in last, on this device, in this workspace: what a new form starts with. Without one it
 * is the first account that counts in what they can spend.
 */
export function useLastAccount() {
  const { user } = useSession()
  const { currentId } = useWorkspaces()
  const accounts = useAccounts()
  const key = (): string => `transactions:last-account:${user.value?.id}:${currentId.value}`

  function remember(id: string | null): void {
    try {
      if (id) window.localStorage.setItem(key(), id)
    } catch {
      // Storage is blocked (private mode): the next form starts with the first account.
    }
  }

  function remembered(): string | null {
    try {
      return window.localStorage.getItem(key())
    } catch {
      return null
    }
  }

  /**
   * The id to start with; null when there is no account to record in.
   *
   *   currency   only one in this currency, for an amount that is there already
   *   except     the other side of a transfer
   */
  function first({ currency, except }: { currency?: string | null; except?: string | null } = {}): string | null {
    const last = remembered()
    const open = accounts.active.value.filter((account) => account.id !== except && (!currency || account.currency === currency))
    return (open.find((account) => account.id === last) ?? open.find((account) => account.include_in_safe_to_spend) ?? open[0])?.id ?? null
  }

  return { first, remember }
}
