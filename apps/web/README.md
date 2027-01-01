# Web

Nuxt 4 (Vue 3.5, Tailwind v4, pnpm, Node 22). One app serves the marketing pages at `/` and the product under `/app`.
Arabic is the default language and has no prefix; English lives under `/en`.

The shell (WP-005) holds sign-in, the design tokens and base components, the API client, and the `/app` frame that
renders from `GET /me/capabilities`. Every feature module, and the super-admin panel, is a Nuxt layer in
`layers/<module>/`; layers there are registered automatically.

## Run it

```bash
cp .env.example .env
pnpm install
pnpm dev          # http://localhost:3000, expects the API on http://localhost:8000 (`make up` at the root)
```

## Commands

| Command | What it does |
|---|---|
| `pnpm lint` | ESLint |
| `pnpm typecheck` | `vue-tsc`, strict |
| `pnpm test` | Vitest: unit tests (`tests/unit`) and Nuxt component tests (`*.nuxt.test.ts`, also in `layers/*/tests`) |
| `pnpm build` | the static build in `.output/public` (`nuxt generate`) |
| `pnpm preview` | serves that build the way production does |
| `pnpm test:e2e` | Playwright against the build with a stubbed API (run `pnpm build` first). `E2E_BASE_URL` points it at a deployed site, `E2E_CHROMIUM` at a browser that is already installed |

## How it is built and served

The site is generated to static files. The marketing pages are pre-rendered for search engines; everything under
`/app`, `/auth`, `/invites` and `/admin` renders in the browser only and starts from `200.html`. Production serves the files from the edge Caddy image
(`infra/deploy`); `scripts/serve-static.mjs` does the same locally and in CI.

Two settings are fixed at build time: `NUXT_PUBLIC_API_BASE` (the API's URL) and `NUXT_PUBLIC_SITE_URL` (this site's
public URL, for canonical and alternate-language links).

Every built page carries a content security policy (`scripts/content-security-policy.ts`): only its own scripts run, and it
talks only to itself and the API. A new outside host, also for an image, has to be added there. `pnpm dev` does not have it,
so try such a change with `pnpm build && pnpm preview`.

The public pages (home, privacy, terms, support) are the layer `layers/site`. Who runs the service and where to write come
from `NUXT_PUBLIC_OPERATOR_NAME` and `NUXT_PUBLIC_CONTACT_EMAIL`. After a change to the privacy policy or the terms, raise
`LEGAL_VERSION` in `app/utils/legal.ts`: it is stored with every new sign-up.

## Installed on a phone

The site can be installed like an app, from the browser. `server/utils/pwa.ts` makes the parts when the site is built: a
manifest per language (`/manifest.webmanifest`, `/en/manifest.webmanifest`) with the name from `app.name`, and the service
worker `/sw.js`. `useInstall()` is behind "Install the app" in the menu and the notice on the home page of a phone: it opens
the browser's own question where there is one, else the steps to do it by hand (every browser on an iPhone).

The service worker stores nothing on the device. It answers with an offline page when a page cannot be loaded, and shows what
comes by push (`layers/notifications` turns that on; a tap opens `/app/notifications/open`, never an address out of the push).
Keep it that way: what it stored of somebody's money would stay on the phone after they sign out. It is not registered under
`pnpm dev`, and browser tests run without it except `install.spec.ts` and `push.spec.ts`.

## Claude

`layers/ai` knows whether Claude can be used and whether the user agreed (`useClaude()`), and has the box to write in. It is what
`layers/onboarding` (`/app/welcome`, where somebody without a workspace starts: `registerWelcome()`) and `layers/assistant` (the
chat at `/app/assistant`, and the widgets `ask_assistant` and `month_insight` of the home page) build on. What Claude writes is
shown as text, never as HTML, and nothing it prepares is sent on without a tap on its card. When the words of the agreement
change (`claude.consent`), raise `consent_version` in the API as well.

`<ClaudeBox>` takes a photo where its parent says `photos`. `shrinkPhoto()` makes it a JPEG of at most 2,000 pixels first, which
also drops what the camera wrote into the file. The microphone is the browser's own speech recognition (`useDictation()`): it is
hidden where there is none (Firefox), and the words only come into the box. The maker of the browser may process the sound, which
is said once on each device before the microphone opens. A card of the chat links to what was saved by `placeOf()` in
`layers/assistant/app/utils/assistant.ts`; a kind it does not know has no link.

## Add a feature layer

```
layers/cards/
  nuxt.config.ts                 its i18n files
  app/plugins/cards.ts           what it registers
  app/pages/app/cards/index.vue  /app/cards, inside the product frame
  app/components/  app/composables/
  i18n/locales/ar.json  en.json
  tests/                         *.test.ts and *.nuxt.test.ts
```

```ts
// nuxt.config.ts
export default defineNuxtConfig({
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
```

```ts
// app/plugins/cards.ts
import { CreditCard } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ 'credit-card': CreditCard })
  registerNav({ cards: { label: 'cards.nav', group: 'cards.group', badge: () => 3 } })
  registerWidgets({ card_due: defineAsyncComponent(() => import('../components/CardDueWidget.vue')) })
  registerQuickActions({ 'card.payment': { label: 'cards.pay', icon: 'credit-card', to: '/app/cards/pay' } })
  registerHeaderActions({ cards: defineAsyncComponent({ loader: () => import('../components/CardsButton.vue'), suspensible: false }) })
  registerSettingsSections([{ key: 'cards', group: 'workspace', label: 'cards.nav', to: '/app/settings/cards', permission: 'cards.manage', order: 70 }])
})
```

- The API decides **what** is shown, by key, in `GET /me/capabilities`. The registry only says **how** a key looks.
  A key nobody registered is ignored; a registered key the API does not send is never rendered. Never test for a
  module key.
- A nav entry goes to the `route` the API sends and uses the icon name it sends unless the definition has its own.
  Instead of `registerNav`, a layer may just add the message `nav.<key>`. The same definition labels the faded entry
  under "More" (`nav_more`).
- A widget gets the props `widgetKey` and `size` (`sm`, `md`, `lg` or `full` on the grid) and loads its own data. Name it
  with the message `dashboard.widgets.<key>` in both languages: that is what the member sees when they arrange the home page.
- `registerWidgetLooks({ key: { hero: true } })` makes a widget the one number the home page opens with, without a card around
  it (`safe_to_spend`). `tile` is a stat tile that goes with it, `place` how far up a card stands while the member has no order
  of their own. Without a hero on the page none of it does anything.
- A quick action has `to`, or `run()` to open something. The first one is the primary tile.
- `registerTopLine(component)` puts one line over every page under `/app`. One layer has it: Announcements.
- `registerFirstStep('/app/accounts/start')` says where a new workspace opens. One layer has it: Accounts.
- A header action is a small round control beside the logo, on every page: a component on its own, such as `<UiIconButton :to>`.
  There is room for one or two.
- Name the module with the messages `modules.<key>.name` and `.description` (features page, permissions).
- Paths in a registration have no language prefix. In templates use `localePath('/app/...')`.
- Optional form fields: `useCapabilities().field('transaction.project')`. When it is false, still show the value
  read-only on a record that has one. Controls: `useCapabilities().can('cards.manage')`, never the role's name.

### State that outlives a page

A page and what it loaded go away when the user or the workspace changes. What a layer keeps outside its pages, in
`useState()` or in a variable of a module, does not. Register once, in the layer's plugin, what empties it:

```ts
const draft = useState<Draft | null>('cards:draft', () => null)
registerStateReset((change) => (draft.value = null)) // change: 'user' | 'workspace'
```

`user` runs when somebody signs in or out and when the session ends (the workspace goes with them), `workspace` when
another workspace opens. Signing out and a session that ended also load the page again from the start; signing in and
changing the workspace do not, so without the reset the next user or workspace sees the old state.

What the layer has to end on the device itself while the session is still there goes into `registerSignOutStep({ before, failed })`:
`before` runs when somebody signs out (3 seconds at most), `failed` when that did not go through.

### Work of several calls

`useWorkspaceApi()` uses the workspace that is open when a call starts. When several calls belong together (read,
change, write back), take the id once and give it to each: `{ workspaceId: useWorkspaces().currentId.value }`.

## What the shell offers

Auto-imported in the app and in every layer. The app itself uses nothing of a layer.

| For | Use |
|---|---|
| Tenant routes (sends `X-Workspace-Id`) | `useWorkspaceApi().get / post / put / patch / delete(path, ...)` |
| User-level and admin routes (no header) | `useApi()`, same methods |
| Loading one thing | `useLoad(loader)`: `data`, `error`, `pending`, `reload()` |
| A cursor-paged list | `useCursorList(fetchPage)` with `<UiLoadMore>` |
| The states of a screen | `<UiAsync :pending :error :empty @retry>` around the content |
| A form | `useFormSubmit()`: `run()`, `pending`, `error`, `errorCode`, `fieldError(name)` |
| An error as a sentence | `useApiErrorMessage()(error)`; add a code's text as `errors.codes.<code>` |
| Short confirmations | `useToasts().success() / .error()` |
| Who is signed in | `useSession()`: `user`, `status`, `load()`, `login()`, `logout()` |
| The workspace | `useWorkspaces()`: `current`, `list`, `open(id)` (switch and go Home; `open(id, path)` goes to a page of it), `create()` |
| A two-factor code | `<UiCodeInput :recovery>` with `twoFactorAnswer(code, recovery)` as the body: takes "123 456" and Arabic digits |
| Currencies, countries, timezones | `currencyChoices()`, `countryChoices()`, `timezoneChoices()`: only codes the API accepts |
| What to show | `useCapabilities()`: `can()`, `field()`, `refresh({ fresh: true })` after changing modules or preferences |
| Typed text that must not vanish | `useUnsavedGuard(() => dirty.value)` with `<UnsavedQuestion :guard>`: asks before the page or a dialog closes, and says so when the form goes away by itself |
| One record on its own page | `useRecord(loader)`: like `useLoad()`, with `set(changed)`, and `refresh()` behind what is on screen (`stale` when that failed) |
| An answer that comes late | `useStillHere()`: whether the page and the workspace are still the ones that asked |
| A POST that must not run twice | `createOnceKey()`: `keyFor(body)` as the `Idempotency-Key`: each body keeps its own until `renew()`, also when another one is sent in between |
| The keyboard focus of a page | `usePageFocus(root)`: gives it to the page when what had it is gone. For one part of it `keepFocus(selector)`, and `rowPlace()` for a list whose row goes away |
| A change whose answer got lost | `isAnswerLost(error)`: it may have been made all the same, so ask for the list again |
| Moving something up or down | `movedOrder(group, shown, id, step)`: the whole group in its new order |
| Money and dates | `<UiMoney :amount :currency plus>`, `formatMoney()`, `formatDate()`, `formatDateTime()` |

Handled centrally, so no screen repeats it: the CSRF cookie, 401 (to sign-in and back), `403 module_disabled`
(capabilities again), `403 workspace_forbidden` (another workspace), the impersonation banner, and another tab that
changed who is signed in (`useIdentity()`: the page loads again, and a write that waited fails with
`identity_changed` instead of going into the wrong account).

The `account` sections under /app/settings open without a workspace too. A page there must not need one.

Base components are `app/components/ui/Ui*.vue`; each file starts with how to use it. The design tokens are in
`app/assets/css/main.css`: use `bg-surface`, `text-muted`, `text-section`, `rounded-card` and so on, never a raw hex
value or a Tailwind default colour (those are switched off).

## The super-admin panel (`layers/admin`)

It builds on the same pieces, without workspaces or capabilities:

- `app/pages/admin.vue` as the parent of `app/pages/admin/*`, with
  `definePageMeta({ layout: 'admin', middleware: ['auth'] })`. `auth` only checks that somebody is signed in and
  brings them back after sign-in; whether they are a super-admin is the API's answer.
- `app/layouts/admin.vue` around `<ShellFrame>` (slots `brand`, `nav`, `banner`, default) with `<ShellLogo>`,
  `<ShellNavItem>`, `<ShellLocaleSwitcher>` and one `<UiToasts />`.
- `useApi()` for `/admin/...`.
- After `POST /admin/impersonations` (sent with `changesSession: true`, since the session is somebody else's from the
  answer on), call `hardNavigate(localePath('/app'))`: a full page load, so nothing of the
  admin stays in memory. The banner appears by itself from the `X-Impersonation` header, and "End" returns to
  `/admin`.

## Tests

`tests/fixtures/data.ts` holds sample answers, checked against `/packages/contracts` by `tests/unit/contract.test.ts`.
`tests/support/fake-api.ts` plays the API with them; `open('/en/app', new FakeApi())` from `tests/support/nuxt.ts`
mounts the whole app at an address, and `stubApi(page)` from `tests/e2e/support.ts` does the same in the browser.

## Rules that tests enforce

- Every registered widget has its name `dashboard.widgets.<key>` in both languages (`tests/widget-names.nuxt.test.ts`).
- The app uses no composable, helper or component of a layer (`tests/unit/shell-alone.test.ts`).
- Every i18n key exists in both `i18n/locales/ar.json` and `en.json` (`tests/unit/i18n-parity.test.ts`).
- The product name is never written in code or templates: use the `app.name` key.
- Use logical CSS properties (`ms-`, `me-`, `ps-`, `pe-`) so right-to-left works without overrides.
  A block that is always left to right keeps its alignment when `ltr-run` sits on an inline element inside it.
- Tailwind reads the class names of the layers (`@source` in `main.css`).
