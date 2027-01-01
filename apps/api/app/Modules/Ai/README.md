# Ai

The only place that talks to the Claude API, and the agreement a user gives before anything of theirs is sent. A platform
module: always on. Contract: `/packages/contracts/openapi/ai.yaml`. Specs: docs/01-architecture.md §15.

## For a module that asks Claude something

| Need | Use |
|---|---|
| Is there a key, did the user agree? | `Support\AiConsents`: refuse with its exceptions (`503 ai_unavailable`, `503 ai_paused`, `403 ai_consent_required`) before anything is saved or a credit is taken |
| Ask | `Support\AiGateway::ask(new AiRequest(...))` with a system prompt, the messages, and either tools or a JSON schema. Call it from a job when somebody would wait more than a few seconds |
| Show it a picture | An `image` block in a message: `['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => ..., 'data' => ...]]`. Without its metadata, see `Assistant\Support\PhotoFile` |
| No answer | It throws `AiFailed` with a reason. Refusals, cut-off answers and network failures all end there |
| An amount from a model or a person | `Support\SpokenMoney`: digits only, no floats, `null` when it is not certain |
| Tests | `Testing\FakeClaude::install($userWhoAgreed)`, then `says()`, `gives()`, `calls()`, `fails()` or `timesOut()`. Nothing leaves the machine |

Never send anything of a user who did not agree. Never save what a model says without the user's approval (CLAUDE.md
rule 11). Never log a prompt or an answer: `ai_jobs` keeps what a call cost, not what was said.

A table with something that may exist only as long as the agreement does references `ai_consents (user_id)` with a
cascade. Taking the agreement back deletes that row, in every workspace at once.

## What it costs, and the stop

A super-admin sees the cost and stops Claude in the panel (`/admin/ai`, `Support\AiReport`): with a switch, or with a limit for
the month (`ai_settings`, one row). `Support\AiBudget` decides. `AiConsents::ensure()` asks it first, and `AiGateway` again before
every call: then `AiFailed::PAUSED` ends the job as any other failure, and the credit goes back. The setting is read fresh, the
sum of the month may be a minute old, calls on their way finish. After each call `AiBudget::watch()` adds up the month and
writes to the super-admins at 80% and at the limit, once each for a month and a limit. While Claude is stopped its refusals are
not in the error log.

`cost_micros` is null when nobody knows the cost: a model that has no price in `config/ai.php`, or a call that timed out. The
limit counts such a call at the dearest price in the list, from its tokens; the report keeps to what is known and says both. So
add the price with the model. An `ai_jobs` row outlives the person and the workspace, without either of them (AccountData).

A month here is one in the platform's timezone. A module whose calls take no `ai_credits`, as `onboarding`, is named in
`AiReport::total()`, which counts messages from credits.

## Settings

`ANTHROPIC_API_KEY` in the environment. Without it `GET /me/ai` says so and the clients hide everything.

| Setting | Default | |
|---|---|---|
| `AI_MODEL` | `claude-opus-5-6` | Needs an organization with 30 days of data retention at Anthropic. `claude-sonnet-5-6` costs half, `claude-haiku-5-5` a fortieth; try the chat well before changing it |
| `AI_EFFORT` | `low` | How much it thinks first. Higher is slower and dearer |
| `AI_TIMEOUT` | 40 | Seconds for a call. One that takes longer is not tried again: a job that asks has eighty |

When the model declines to answer, the API lets another Claude model try in the same call (`fallbacks`). What the panel shows is an estimate from `config/ai.php`.
The Claude Console has the real one, and a monthly spend limit.

Raise `consent_version` when who gets the data or what is sent changes: everybody is asked again. Change with it the words
of the agreement and their version in both apps (`apps/web/layers/ai`, `apps/mobile/lib/features/ai`) and the privacy policy
(`apps/web/layers/site`). Who agreed to an older text keeps their chats: `agreed_before` has the apps say that it changed, and
agreeing again writes over the same row. An app with older words offers no way to agree.
