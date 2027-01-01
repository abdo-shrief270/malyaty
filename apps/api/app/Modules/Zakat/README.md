# Zakat

An estimate of the zakat of one member in one workspace, what was calculated for a year, and its payments (WP-202). The rules are in
`packages/contracts/openapi/zakat.yaml`. The module needs holdings, and is off in a new workspace.

- **All of it belongs to one member.** Nobody else reads it, the owner of the workspace included: every query goes through `of($userId)`
  (`Models\Concerns\OfOneMember`), and its entries in the activity log are private. A new table, error or widget must keep it so. A payment
  is an expense, and who sees the account sees that.
- **`Support\Estimator`** works out what it would be today from `Support\Wealth`: what the member sees, and what of it counts by default or by
  their choice. Loans and instalments come from `Scheduled\Support\OpenDebt` while that module is on: what is to pay by today, not what comes. It stores nothing. `Actions\CalculateZakat` keeps the result for the day it is due, without names.
- **Days.** `Support\HijriDate` is the Umm al-Qura calendar of ICU, and `Support\Hawl` the day each year begins and ends. Changing from one
  calendar to the other keeps the day it began.
- **What is paid** is what the transactions of `zakat_payments` say while they are posted. So cancelling or changing one is right at once.
  The row also has that as the member saw it last (`Listeners\FollowTransaction`): when the account is hidden from them, `known()` says
  that and nothing newer.
- **The year** a kept one is of is the one whose end is nearest (`ZakatCalculation::scopeNear`), so another calendar or first day asks for no
  year twice.
- **The category "Zakat"** (`Actions\EnsureZakatCategory`): the one a workspace starts with becomes a system category when the module is
  switched on, or one is made. Not with the first payment: everybody would see that somebody has paid. Without the module it is a category
  like any other, and can be deleted.

Lock order: the category on its own first, then account, transaction and last `Support\MemberTurn`. Who has the turn waits for nothing else.
