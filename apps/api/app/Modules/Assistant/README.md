# Assistant

The chat in which Claude answers from the user's data and prepares changes. A feature module, on by default; an owner can
switch it off. Contract: `/packages/contracts/openapi/assistant.yaml`. It needs a key and the user's agreement (`Ai`).

## How a message is answered

`SendMessage` saves the text, takes one `ai_credits` and queues `AnswerMessageJob`. `AnswerMessage` asks Claude with the
tools the member may use and runs what it calls, a few rounds at most, then saves the answer. Clients poll. When no answer
comes, `GiveUpMessage` marks it failed and gives the credit back.

A chat belongs to its member alone. Support that acts as a user is refused every route here (`config/admin.php`). A chat that
is deleted, or whose member takes the agreement back, is gone at once: an answer on its way stops before the next request to
Claude, and no copy of a response is kept, which is why these routes do without the `idempotent` middleware.

## Tools

A tool (`Tools/`) never touches a model or an Action of another module. It calls the routes of our own API through
`Support\InnerApi`, as the member, in their workspace. So it can do exactly what they can, and a private account of somebody
else does not exist for it.

- `ReadTool` gives Claude what the API answered, with amounts as text ("1500.50 EGP").
- `WriteTool::perform()` makes the change and describes it as a `Card`, from what the API answered. It runs twice.
  `PrepareAction` runs it in a transaction that is rolled back and keeps the card. `ConfirmAction` runs it again on the
  user's tap and commits, unless the card says something else by now: then the user is shown the new card and asked
  again. Claude has no way to confirm.

To add one: a class in `Tools/`, a line in `Support\Toolbox`, words in `lang/*/cards.php`, a test in `Tests/CardTest.php`.
Everything it does has to be undone by a rollback, so no email, file or outside call that does not wait for the commit.

What an account, a contact or a note is called may be written by somebody else. The instructions tell Claude that such text is
data. That is not what protects the user: the card is.
