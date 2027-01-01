# 04 — Modules, capabilities and onboarding

How one registry drives onboarding, the adaptive UI, permissions and future
paid plans.

## 1. Module manifest

Each API module has a `module.php` returning its manifest. Example:

```php
return [
    'key' => 'credit_cards',
    'requires' => ['scheduled'],
    'workspace_types' => ['personal', 'business'],
    'core' => false,
    'permissions' => ['credit_cards.view', 'credit_cards.manage'],
    'nav' => [
        ['key' => 'cards', 'route' => '/app/cards', 'icon' => 'credit-card',
         'order' => 55, 'permission' => 'credit_cards.view'],
    ],
    'widgets' => [
        ['key' => 'card_due', 'size' => 'sm', 'permission' => 'credit_cards.view'],
    ],
    'quick_actions' => ['card.payment'],
    'fields' => [],
    'auto_enable_on' => ['account.created:type=credit_card'],
    'suggest_when' => [],
    'forecast_contributor' => StatementsContributor::class,
];
```

Rules:

- Enabling a module enables everything in `requires`.
- Disabling a module is refused while an enabled module requires it; the
  response lists the dependants.
- Disabling hides UI and blocks routes. It never deletes data.
- A form field controlled by a disabled module stays visible read-only on a
  record that already has a value.

## 2. Module list

Core modules are always on and cannot be disabled: `accounts`, `categories`,
`contacts`, `transactions`, `attachments`, `dashboard`, `reports`,
`notifications`. What a module tells its members about is registered in code
(`apps/api/app/Modules/Notifications/README.md`), and the settings show it only
while the module is on and the role allows it.

| Key | Requires | Types | Auto-enable trigger | Suggest when |
|---|---|---|---|---|
| multi_currency | — | both | Account created in a non-base currency | — |
| scheduled | — | both | — | Same description and amount three months running |
| credit_cards | scheduled | both | Account of type `credit_card` created | — |
| holdings | — | both | — | Category "gold" or "certificate" used |
| people_ledger | — | both | — | Transfers or expenses repeatedly naming the same person |
| shared_expenses | people_ledger | personal | — | Several split-looking expenses with a contact |
| projects | — | both | — | Several income transactions from client contacts |
| invoicing | projects | both | — | Milestones marked paid without invoices |
| time_tracking | projects | both | Project created with `billing_type = hourly` | — |
| cost_centers | — | both | — | Fuel or maintenance categories used often |
| budgets | — | both | — | Three full months of data and no budget |
| goals | — | both | — | Regular transfers to a savings account |
| forecast | scheduled | both | First scheduled item created | — |
| planning | forecast | both | First scheduled item created | Three or more debts active |
| calendar | scheduled | both | First scheduled item created | — |
| zakat | holdings | both | — | Gold or savings holdings present near the hawl date |
| ai_entry | — | both | — | Ten manual entries in a week |
| assistant | — | both | — | — |
| imports | — | both | — | — |
| rules | — | both | — | Same manual categorisation repeated |
| webhooks_in | — | both | — | — |
| webhooks_out | — | both | — | — |
| api_tokens | — | both | — | — |
| branches | — | business | — | — |
| departments | — | business | — | — |
| vendors | — | business | — | Expenses to vendor contacts |
| approvals | — | business | — | More than two members with create rights |
| custody | — | business | — | Transfers to employee contacts |
| claims | approvals | business | — | — |

Cross-workspace transfer and the consolidated view are user-level features,
shown when the user belongs to two or more workspaces.

## 3. Capabilities endpoint

`GET /me/capabilities` is the only source the clients use to build the UI.

```json
{
  "workspace": { "id": "01J...", "type": "personal",
                 "base_currency": "EGP", "budget_mode": "category_limit" },
  "role": "owner",
  "permissions": ["transactions.view", "transactions.create"],
  "modules": {
    "scheduled":    { "state": "enabled" },
    "credit_cards": { "state": "enabled" },
    "projects":     { "state": "available" },
    "zakat":        { "state": "hidden" },
    "custody":      { "state": "unavailable", "reason": "workspace_type" }
  },
  "nav":      [{ "key": "dashboard", "route": "/app", "icon": "home" }],
  "nav_more": [{ "key": "projects", "module": "projects" }],
  "widgets":  [{ "key": "safe_to_spend", "size": "lg" },
               { "key": "forecast", "size": "lg" }],
  "quick_actions": ["transaction.expense", "transaction.income",
                    "transaction.transfer", "ai.receipt"],
  "quick_actions_more": ["goal.contribution", "loan.create"],
  "fields": { "transaction.project": false, "transaction.cost_center": true,
              "transaction.branch": false, "transaction.department": false },
  "limits": { "ai_credits": { "used": 12, "limit": 100, "period": "2027-01" } }
}
```

Module states:

| State | Meaning | UI |
|---|---|---|
| enabled | Plan, workspace and role all allow it | In navigation |
| available | Could be enabled by someone with rights | Faded, in the collapsed "More" section |
| hidden | Enabled, but this user hid it | Not shown; listed on the features page |
| unavailable | Plan, workspace type or role forbids it, or it is on and a super-admin paused it for everybody (`paused`, with a `message`) | Not shown |

The response is cached per user and workspace and invalidated when modules,
roles, plan, pauses or UI prefs change. Clients refetch on workspace switch and
when the API returns `403 module_disabled` or `503 module_paused`. A pause stops
people, not the machine: jobs and records of other modules go on.

## 4. Onboarding flow

**What works today.** `/app/welcome` on the web and the first page of the phone
app ask one question at a time:
what it is for (own money, freelance work, a company and its name), where the
money is, the main currency, how much is in each place, and then shows
everything once for approval. Buttons answer at once and need no AI. Whoever
has agreed to it can type instead: Claude reads the text
(`POST /onboarding/interpret`), fills every answer it finds in it, and the next
question is the first one that is still open. Nothing is saved before
`POST /onboarding/complete`, which makes the workspace, its accounts and its
modules in one go. Typed text is not kept. It uses no `ai_credits`, because
there is no workspace yet; it is limited for each user instead.

**The plan for the rest.** All paths converge on the review screen.

```
1. Entry        pick a persona            or   "describe it in your own words"
2. Situation    questions pre-answered         AI fills the same answers
                from the persona
3. Review       list of modules with toggles (the direct feature list)
4. Setup        base currency, first accounts and balances
5. Done         dashboard built from the result
```

- Target: three taps for a user who accepts the defaults.
- "Skip" applies the `essentials` preset and goes to step 4.
- The AI path sends the free text to `suggestModules`, which returns the same
  answer structure as step 2. It consumes AI credits; if the quota is
  exhausted the option is hidden.
- Answers are stored in `onboarding_responses` and emitted as product events.
- An invited member skips this flow and gets a short tour based on their role.

### Personas

| Persona | Workspace type | Modules on | Budget mode | Dashboard starts with |
|---|---|---|---|---|
| essentials | personal | scheduled, forecast | none | safe-to-spend, recent transactions |
| employee | personal | scheduled, forecast, calendar, budgets, goals | category_limit | safe-to-spend, forecast, budgets |
| freelancer | personal | scheduled, forecast, calendar, projects, invoicing, multi_currency, goals | none | safe-to-spend, receivables, forecast |
| household | personal | scheduled, forecast, calendar, budgets, goals, people_ledger | envelope | safe-to-spend, budgets, upcoming |
| business | business | scheduled, forecast, calendar, vendors, approvals, departments, projects, invoicing | none | cash position, payables and receivables, approvals inbox |

**What works today** (before WP-601): `essentials`, `freelancer` and `business`,
kept in `workspaces.persona`. The type cannot change; a personal workspace can
switch between `essentials` and `freelancer` in its settings.

| | essentials | freelancer | business |
|---|---|---|---|
| Modules switched on at the start | assistant, scheduled, budgets, goals, people_ledger, shared_expenses, forecast, calendar, planning | assistant, scheduled, multi_currency, projects, invoicing, budgets, goals, people_ledger, forecast, calendar, planning | assistant, scheduled, departments |
| Starting categories | personal set | freelance set: work first, then their own spending | business set |
| Navigation starts with | the order of the manifests | transactions, invoices, projects, accounts, dues, contacts | the order of the manifests |
| Home actions | Spent, Received, Moved | Spent, Received, New invoice (Owed to you while `invoicing` is off) | Spent, Received, Moved |

`credit_cards` is on from the first shared card account on, and is offered in
Features to workspaces that had one before it was built.

The defaults are in `Entitlements\Support\PersonaDefaults` and
`Categories\Support\DefaultCategories`. What a member arranged for themselves
wins over them. A switch changes navigation and home actions; it leaves modules
and categories as they are. On web, a new user is taken to `/app/welcome`
(above); another workspace is made at `/app/workspaces/new`, followed by the
first accounts (`/app/accounts/start`, which a layer names with
`registerFirstStep`). The phone app does the same: `Feature.welcome` for
somebody without a workspace, the shell's form and `Feature.firstStep` for
another one.

### Situation questions

Each answer adds modules on top of the persona.

| Question | Answer | Adds |
|---|---|---|
| What do you have? | Credit card | credit_cards |
| | Installments or loans | scheduled, planning |
| | A car or another asset with running costs | cost_centers |
| | Gam'eya | scheduled |
| | Gold, certificates or deposits | holdings |
| | Income or accounts in another currency | multi_currency |
| | Clients who pay you | projects, invoicing |
| | People you lend to or split costs with | people_ledger, shared_expenses |
| What do you want? | See where my money goes | budgets (category_limit) |
| | Get out of debt | planning |
| | Save for something | goals |
| | Track my clients and what they owe | projects, invoicing |
| | Record less by hand | ai_entry, imports, rules |
| Business only | More than one branch | branches |
| | Employees spend company money | custody, claims |

## 5. After onboarding

| Mechanism | Behaviour |
|---|---|
| Features page | Every module with a description, state and toggle. Owners and admins toggle workspace modules; any member can hide a module for themselves |
| Auto-enable | Fires only on the unambiguous triggers in the table above. Shows a notice with an undo action |
| Suggestions | A daily job evaluates `suggest_when`. At most one suggestion per user per week. "Never" is permanent for that module |
| Faded section | `nav_more` lists available modules at the bottom of the navigation, collapsed by default |

## 6. Client rendering rules

- Navigation, dashboard and quick-add are built from the capabilities
  response. No client code checks a module key to decide whether a nav item
  exists; it renders what it is given.
- `quick_actions_more` is what the member may add to their own quick actions
  (`PUT /me/ui-prefs`): the standard ones are about three.
- Optional form fields check `fields[...]`.
- The dashboard is a grid of widgets. Each widget is a self-contained
  component registered by key inside its module's layer or feature folder.
  Unknown keys are ignored, so the API can ship a widget before a client
  does.
- Mobile bottom navigation shows the first four `nav` entries plus "More".
- Users reorder and hide widgets; the result is saved through
  `PUT /me/ui-prefs`.

## 7. Plans

At launch there is one plan, `free`, containing every module, with limits:

| Metric | Purpose |
|---|---|
| ai_credits | Receipt, text, voice and assistant messages per month |
| storage_bytes | Attachments and exports |
| webhook_events | Inbound events per month |
| api_requests | Public API calls per day |
| members | Members per workspace |

Introducing paid plans later means adding `plans` rows and moving modules and
limits between them. No module code changes.
