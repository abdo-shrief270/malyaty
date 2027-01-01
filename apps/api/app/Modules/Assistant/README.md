# Assistant

The chat in which Claude answers from the user's data and prepares changes, and its look at a month. A feature module, on by default; an owner can
switch it off. Contract: `/packages/contracts/openapi/assistant.yaml`. It needs a key and the user's agreement (`Ai`).

## How a message is answered

`SendMessage` saves the text, takes one `ai_credits` and queues `AnswerMessageJob`. `AnswerMessage` asks Claude with the
tools the member may use and runs what it calls, a few rounds at most, then saves the answer. Clients poll. When no answer
comes, `GiveUpMessage` marks it failed and gives the credit back.

A chat belongs to its member alone. Support that acts as a user is refused every route here (`config/admin.php`). A chat that
is deleted, or whose member takes the agreement back, is gone at once: an answer on its way stops before the next request to
Claude, and no copy of a response is kept, which is why these routes do without the `idempotent` middleware.

## Photos

A message can come with one photo, such as of a receipt. `Support\PhotoFile` draws it anew as a JPEG of at most 2,000 pixels, so
the place and the phone it was taken with are never kept and never sent on. It lies in the database (`assistant_photos`), where it
goes with its message, its chat, the agreement and the account, and after 30 days in any case (`assistant:prune-photos`, every
night). Do not load it with the messages: `withExists('photo')` says whether there is one.

Drawing a photo is what a small file can use to take the server's memory: at 8 million pixels, the most that is allowed, it takes
up to 95 MB. So `SendMessage` first makes sure that the message can be sent at all, and photos are drawn one at a time for the
whole server. Who waits longer than four seconds gets `503 service_unavailable`.

Claude gets the newest photo of what it reads again, and a line in the place of older ones. A tool with `attach_photo` puts it on
the transaction it makes, through `POST /attachments` like any other file (`Tools\ReceiptPhoto`). Which photo that is, our code
writes into the input when the card is made. When the photo is gone or the storage is full, the card says so and the rest is
saved all the same.

## A look at a month

`AskInsight` takes one `ai_credits` and queues `WriteInsightJob`; there is one row for each member and month, and asking again
writes over it. `Support\MonthFacts` collects the reports, budgets, goals, what is owed, what comes up and the projects through
`Support\InnerApi`, so two members get what each of them may see, and nobody reads somebody else's.

Claude may not work anything out. What needs arithmetic, such as "+25%", is in the facts, and `Support\Figures` looks up every
number it wrote: a point with one that was not given is left out. So is one with an amount in words ("five thousand", "خمسمية"), in
short ("5k") or with another currency than its own (`Support\CurrencyWords`). To show Claude more, add it to `MonthFacts`, without ids, and
names under one of the keys in `Figures::NAMES`.
A budget for a number of days is not among the budgets of a month, because what is spent of it is not that month's.

`ask_id` is new each time. A job of an earlier time finds nothing to write to, and nothing to give back.

## Reporting an answer

`ReportAnswer` sends what Claude wrote in one answer, or about a month, to us as a message of the module `Feedback`, where the panel
shows it. Google Play asks for this. Only Claude's words go along, never what the member wrote before, and the apps say so first.

## Tools

A tool (`Tools/`) never touches a model or an Action of another module. It calls the routes of our own API through
`Support\InnerApi`, as the member, in their workspace. So it can do exactly what they can, and a private account of somebody
else does not exist for it.

- `ReadTool` gives Claude what the API answered, with amounts as text ("1500.50 EGP"). Leave out what no answer needs: addresses,
  bank details, and phone and email of a contact it did not ask for by itself (`ListInvoices`, `ListContacts`).
- `WriteTool::perform()` makes the change and describes it as a `Card`, from what the API answered. It runs twice.
  `PrepareAction` runs it in a transaction that is rolled back and keeps the card. `ConfirmAction` runs it again on the
  user's tap and commits, unless the card says something else by now: then the user is shown the new card and asked
  again. Claude has no way to confirm.

To add one: a class in `Tools/`, a line in `Support\Toolbox`, words in `lang/*/cards.php`, a test in `Tests/CardTest.php`.
What a change brings along in other records stands on the card too, such as a stage that is owed again or an invoice that is
paid with its due. When a card says something else than before, its `revision` goes up, and an approval names the one it saw.

A tool that may switch a module on takes the workspace's row (`WriteTool::holdWorkspace()`) before it writes anything, but after
the rows that others hold while they write: a contact, a project. `Tests/CardConcurrencyTest.php` has the cases.

`save_budgets` takes the turn of Budgets first (`WriteTool::holdPlan()`), because it adds to what it reads: Claude may not work out a sum,
so it says `add` and `take`. It never leaves a way of planning by accident, only when the user asked for another (`way`), and the card
names what comes back from an earlier time in it. `put_aside` reads the goal without holding it: accounts and transactions
come before a goal. It can record the transfer too. Accounts that are private are refused, because everybody sees goals.
A transaction that is removed takes what was put aside from it out of its goal; `GoalCards` shows that on the card. Cards about plans and
goals say that everybody in the workspace sees them, also in one with a single member: others may join.

Loans and shared expenses (`SaveLoan`, `SplitExpense`): what is lent, borrowed, paid back or paid for others is neither income nor
spending, and the card says so. So `SettleDue` takes no category for it, and the categories of it are marked in what Claude reads. Claude does not
divide: the share it leaves open gets the rest in `SplitExpense`, which takes the way from what the shares have and refuses a mix, and `ListSharedExpenses` adds up. Both are taken back with `DeleteRecord`.
What is owed is seen by everybody, also when the money is in a private account; then the card tells what the others see, and a recorded expense is not split without a title, because its description would be shown. These
tools switch no module on, so they leave the workspace's row alone and take the order of locks of their module.

What is paid in parts (`SavePlan`) is a scheduled item, and the app works out its payments: a tool only divides a price by their number, and what a loan costs in all comes from the preview.
`SaveScheduled` refuses the terms of one. `SettleScheduled` goes by the direction of the day, not of the item: the turn of a gam'eya comes in. What of a payment is spending or income, how far the plan is and what others
see is said by `PlanCards::recorded()`. Something paid all at once is one transaction on the first open day, and that is how its card finds it.
A credit card of the bank is named by its account everywhere, also in `link`. `BankCards` says what becomes of what is to pay and of the limit; paying one is a transfer. Its settings are written as a whole, so `SaveCreditCard` holds
the account before it reads them (`WriteTool::holdAccount()`).
Cars and other things (`ListAssets`, `SaveAsset`, `LogAsset`, `SaveAssetReminder`; `Support\Assets` reads and `AssetCards` writes for them): an entry of fuel records its expense too, and
the card comes from both. Everybody sees the entry, also when the money is in a private account; then the card tells what the others see. An odometer can make a reminder due, or not due any more,
which stands on the card. Claude may not add, so "in 10,000 km" is `due_after_km`, and the tool counts on from the last reading. These switch no module on and take no lock of their own: one call of the API does all of it in its own order.
The names of cars are in the context, because a wash is said without asking for the car.
A tool that only wants to say more with something of another module asks `Refusal::isOutOfReach()`: the module can be off, paused by the admins (`503 module_paused`) or not this member's to see, and none of that
may stop a message, a card or an insight.
What is owned (`SaveHolding`, `ShowWorth`): nothing of it is money in an account, and the card says so. `HoldingCards` reads what a certificate has planned in `scheduled` before and
after, because somebody may have changed the plan on its own, and names the payouts that are cancelled while they wait.
Zakat is its member's alone and about their faith. So Claude gets it only from `ShowZakat`, when they ask: never put it in `MonthFacts`, `Instructions::context()` or an answer of another tool. `MonthFacts` leaves out its
category too, also where the module is off or paused: no line, no budget, and not in the sum of the category above it, only in what the month came to. `ShowWorth` leaves out whether something counts for it. A card can name it (`ZakatCards`), because what stands on a card is not sent to Claude, only what it passed itself, in the same chat. The choices of what counts are written as a whole, so `SaveZakat` takes the turn of
the member before it reads them; it locks nothing after that but their zakat. `PayZakat` keeps no zakat on the way, because that turn comes after the account.
Looking ahead (`LookAhead`, `WhatIsComing`, `WhatIf`, `SaveScenario`): Claude may not compare, so an answer says by itself what is not enough and by how much (`AheadView`). `what_if` looks a
month past the last change unless another time is asked for, because the forecast drops what comes after its end without a word. It saves nothing and makes no card. A scenario is its member's own, so its card and what Claude reads name only what they see. The card does
not say what the scenario comes to: that is another number by the next day. `what_is_coming` is the calendar without what was recorded. What counts is a part of `change_settings`, on a card of its own because of the locks. The
address of a calendar feed is a key, so no tool makes, reads or names one.

Everything it does has to be undone by a rollback, so no email or outside call that does not wait for the commit, and no count in
Redis that does not come back (`Invoicing\Actions\SendInvoice` shows how). A file only
through `POST /attachments`: while a card is prepared nothing is written to the disk (`FileStore::withoutWriting`), and after the tap
`AddAttachment` deletes it again when the transaction is rolled back.

What an account, a contact or a note is called may be written by somebody else. The instructions tell Claude that such text is
data. That is not what protects the user: the card is.
