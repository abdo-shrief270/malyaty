# 06 — Design system

How Malyaty looks and reads on web and mobile. WP-005 (web shell) and WP-006
(mobile shell) turn the tokens below into code; every later work package
builds its screens from them. The reference screenshots are in
`docs/design/`. If a screenshot and this file disagree, this file wins. If
this file and another doc in `docs/` disagree, stop and report.

## 1. Direction

The buttons are **Round** (called "C"), chosen by the owner on 2026-12-31 from
three samples because the first ones were too big. The screenshots in
`docs/design/` are older and still show those.

The direction is **Simple** (called "D" during the design rounds), chosen by
the owner on 2026-12-22 with one requirement: the same design must suit every
account type, from one salaried person to a small company.

Principles:

1. **One number first.** Every home screen opens with one large figure and
   one plain sentence that says what it means.
2. **Plain words.** Labels say what a person would say, not what a ledger
   would. "You can spend", not "Safe-to-spend balance".
3. **Named actions.** The main actions of the home screen are circles with an
   icon and a word under it. No icon-only primary actions.
4. **One shell, different content.** Layout, type and colour never change
   between account types. Only the content does, and it comes from
   `GET /me/capabilities` (golden rule 6).
5. **Calm surface.** White ground, one blue, no gradients, no shadows, no
   decorative borders.

## 2. Colour

Light theme. Tokens are named by role so a dark theme can map them later.

| Token | Hex | Use |
|---|---|---|
| `ground` | `#FFFFFF` | Page background |
| `surface` | `#F2F5FA` | Cards, stat tiles, side navigation, icon buttons |
| `line` | `#E2E7F0` | Row dividers, top border of the bottom bar |
| `ink` | `#0F1B2D` | Primary text and figures |
| `muted` | `#525E76` | Secondary text, currency codes, inactive navigation |
| `primary` | `#1D55E8` | Primary button, active navigation, links, progress |
| `primary-strong` | `#1642B8` | Text and icons on `primary-soft`, link hover |
| `primary-soft` | `#E4ECFF` | Circles of the other home actions, chosen filters, active navigation background, avatars |
| `positive` | `#0B6B45` | Incoming amounts (always with a `+` sign) |
| `attention` | `#8A4B00` | Late, due soon, waiting for approval |
| `danger` | `#B3261E` | Destructive actions and errors |

Rules:

- Text pairs above all pass WCAG AA (4.5:1) on `ground` and on `surface`;
  white on `primary` is 5.97:1. Do not introduce a text colour without
  checking it on both backgrounds.
- Colour never carries meaning alone: incoming money has a `+`, a late item
  says "late", a status has a word.
- Category colours (the data model allows a colour per category) are chosen
  by the user and appear only as small dots or icon tints, never as card
  backgrounds.

## 3. Type

One family for Arabic and Latin: **Cairo** (Google Fonts, SIL Open Font
License), weights 400, 500, 600, 700, 800. Bundle the font files with the
apps; do not load them from a third-party host at runtime.

| Role | Size / weight | Where |
|---|---|---|
| Hero figure | 62 / 800 mobile, 72 / 800 web, line height 1.15, letter spacing -1px | The one number on a home screen |
| Page title | 26 / 800 | Web page heading |
| Workspace name | 21 / 700 | Header of the mobile home |
| Section title | 18 / 700 | "Coming up", card headings |
| Stat figure | 20 / 700 mobile, 24 / 700 web | Stat tiles |
| Row title | 16.5 / 600 | List rows |
| Amount in a row | 17.5 / 700 | List rows |
| Body | 15.5 / 400 | Sentences |
| Button | 14.5 / 600 | All buttons, chips and home actions |
| Caption | 13.5 / 400 | Row subtitles, tile labels |
| Navigation label | 12 / 600, 700 when active | Mobile bottom bar |

- Line height 1.5 everywhere except the hero figure.
- Nothing below 12px. Body text is never below 15px on mobile.
- Figures use tabular numerals (`font-variant-numeric: tabular-nums`,
  `FontFeature.tabularFigures()`).

## 4. Shape, space and touch

| Token | Value |
|---|---|
| Radius: card | 22 |
| Radius: stat tile | 18 |
| Radius: field, workspace switcher, choice | 14 |
| Radius: navigation item | 12 |
| Radius: button, chip, badge | 999 |
| Button height | 40 web, 44 on a phone; small button and chip 34 |
| Field height (web) | 44 |
| Home action | Circle, 48, with a 22px icon |
| Icon button | Circle, 40 |
| Spacing unit | 4 |
| Page gutter | 20 mobile, 32 web |
| Gap between sections | 18 mobile, 22 web |
| Card padding | 18 to 22 |
| Minimum touch target | 44, also where the button looks smaller |

Cards are a `surface` fill on the `ground`, with no border and no shadow.
Rows inside a card are separated by a 1px `line`.

A button may look lower than 44, but on a touch screen it always answers in an
area 44 high: `touch-area` on web, `TouchArea` or Material's own padding in
Flutter.

Icons are 24px outline icons (17 in a button) with a 1.75px stroke and round caps and joins.
Use one outline icon set across web and mobile (WP-005 picks it; the
mockups are drawn in the style of Lucide). Never use emoji as icons.

## 5. Numbers, money and language

- Western digits (0-9) in both languages.
- Arabic: number, then the currency: `4,250 ج.م`. English: code, then the
  number: `EGP 4,250`. The currency is smaller and `muted`.
- Amounts are always laid out left to right, also inside Arabic text.
- Incoming amounts are `positive` with a leading `+`. Outgoing amounts in a
  list are `ink` with no sign. A minus sign is used only where incoming and
  outgoing sit in one signed column (timelines, statements).
- Arabic copy is simple Modern Standard Arabic that reads naturally in
  Egypt: short verbs, second person, no finance jargon. English copy follows
  the same tone. Examples:

| Key idea | Arabic | English |
|---|---|---|
| Safe-to-spend label | تقدر تصرف | You can spend |
| Its sentence | حتى راتبك يوم 28 ديسمبر | until payday on Dec 28 |
| Upcoming list | القادم | Coming up |
| Quick actions | صرفت · استلمت · حوّلت | Spent · Received · Moved |
| Business hero | السيولة المتاحة | Available cash |
| Approvals inbox | بانتظار موافقتك | Waiting for you |

  These are examples of tone, not hardcoded strings: every string is an i18n
  key in both languages (golden rule 9).
- Layout uses logical properties only, so Arabic (RTL) and English (LTR)
  share one implementation. Time-series charts keep time running left to
  right in both languages.

## 6. Components

| Component | Description |
|---|---|
| Header (mobile) | Greeting in `muted`, workspace switcher (name plus chevron) under it, member initials when the workspace has more than one member, bell icon button |
| Hero | Label (17 / 500, `muted`), hero figure with currency, one sentence (`muted`). No card around it |
| Stat tile | `surface` tile: caption label, stat figure. Two per row on mobile, up to four on web |
| Home action | An icon in a circle, its word under it in `ink`. The first circle is `primary` with a white icon; the others are `primary-soft` with a `primary-strong` icon. Three per row on mobile. Only for the actions of a home screen and for picking a file source |
| List card | Section title with a "See all" link, then a `surface` card of rows: title, caption, amount at the end. Row height 68 or more |
| Bottom bar (mobile) | The first four `nav` entries plus "More" (docs/04, section 6). Icon over label, active entry in `primary` |
| Side navigation (web) | `surface` column: logo, workspace switcher card, `nav` entries (active entry on `primary-soft`), group captions, count badges in `primary`. It stacks above the content on narrow screens |
| Buttons | Fully round, no outline. Primary: `primary` fill, white text. Secondary: a quiet fill, `ink` text: `surface` on the page, `ground` on a card (`bg-quiet` on web, `OnSurface` in Flutter) |
| Status text | A word in `attention` or `positive` at caption size and weight 600. Chips are used only for filters |

Every screen also needs its empty, loading and error states (definition of
done). Empty states use one sentence and one primary button; loading uses
`surface` skeleton blocks in the shape of the content; errors use one
sentence in `ink` with a secondary "Try again" button.

## 7. Home screen by account type

The layout is fixed: header, hero, stat tiles, home actions, list. The
content is what the capabilities response gives for the workspace. The
defaults below match the personas in `docs/04-modules-and-onboarding.md`.

| Account type | Hero | Stat tiles | Home actions | List | Bar entries after Home and Transactions |
|---|---|---|---|---|---|
| Individual | Safe-to-spend, "until payday on …" | Balance, commitments | Spent, Received, Moved | Upcoming commitments | Commitments, Budgets |
| Freelancer | Safe-to-spend, "after your commitments to …" | Clients owe you, overdue invoices | Spent, Received, Invoice | Receivables and commitments, incoming marked `+` | Clients, Commitments |
| Household | Safe-to-spend, "after the home commitments to …" | Budget left, shared goal | Spent, Received, Moved | Upcoming commitments | Budgets, Commitments |
| Company | Cash position ("Available cash"), "after vendor bills due this month" | Waiting for you (approvals), open custody | Expense, Vendor bill, Custody | Payables, and approvals marked in `attention` | Vendors, Approvals |

Until those features exist, every type has the tiles Account balances, They owe
you and You owe, and the home actions in "What works today" of
`docs/04-modules-and-onboarding.md`.

On web the company home adds a cash forecast card beside the hero and an
approvals inbox with Approve and Reject on each row
(`docs/design/web-home-company-*.png`).

Reference screenshots: `docs/design/home-<type>-<ar|en>.png` (390 x 844
points, rendered at 2x) and `docs/design/web-home-company-<ar|en>.png`
(1440 wide). All figures and names in them are sample data.

## 8. Token names in code

WP-005 declares the tokens in the Tailwind v4 theme and WP-006 in one
Flutter theme file. Feature code uses the tokens and never a raw hex value.

| Token | Tailwind v4 (`@theme`) | Flutter |
|---|---|---|
| `ground` | `--color-ground` | `AppColors.ground` |
| `surface` | `--color-surface` | `AppColors.surface` |
| `line` | `--color-line` | `AppColors.line` |
| `ink` | `--color-ink` | `AppColors.ink` |
| `muted` | `--color-muted` | `AppColors.muted` |
| `primary` | `--color-primary` | `AppColors.primary` |
| `primary-strong` | `--color-primary-strong` | `AppColors.primaryStrong` |
| `primary-soft` | `--color-primary-soft` | `AppColors.primarySoft` |
| `positive` | `--color-positive` | `AppColors.positive` |
| `attention` | `--color-attention` | `AppColors.attention` |
| `danger` | `--color-danger` | `AppColors.danger` |
| Font family | `--font-sans: 'Cairo', system-ui, sans-serif` | `fontFamily: 'Cairo'` |
| Radii | `--radius-card: 22px`, `--radius-tile: 18px`, `--radius-field: 14px`, `--radius-nav: 12px`; buttons `rounded-full` | `AppRadius.card`, `.tile`, `.field`, `.nav`; buttons `.pill` |

## 9. Logo

The mark is the Coin: the letter م drawn as a coin (the loop) with a tail.
It is two strokes on a 100 unit grid, stroke 14, round caps and joins: a
circle of radius 20 centred at (63, 36), and a line from (63, 56) left to
(22, 56) then down to (22, 90). It is always one colour: white on `primary`,
or `primary` on white. Do not add a gradient, an outline or a second colour.

The name beside the mark is never drawn artwork. It is the app name
(`config('app.name')`, i18n key `app.name`) set in Cairo 800 at about 0.6 of
the tile height, after the mark in reading order. The owner may rename the
product: the mark stays, and the only files that carry the name as pixels are
the two feature graphics, which are exported again from their source.

| File | What it is |
|---|---|
| `docs/design/logo/mark.svg`, `mark-white.svg` | The mark alone, on a transparent ground |
| `docs/design/logo/app-icon.svg` | The app icon master: full square in `primary`, the mark at 54% of the height. The platform rounds the corners |
| `docs/design/logo/favicon.svg` | Rounded tile for browser tabs |
| `docs/design/logo/feature-graphic.html` | Source of the Google Play feature graphics, with the name and the line under it as text |
| `docs/design/logo.png` | Overview of all of the above |

Exports already in place, all made from those files:

| Where | Files |
|---|---|
| Web | `apps/web/public/favicon.ico` (16, 32, 48), `favicon.svg`, `apple-touch-icon.png`; for the installed web app `apps/web/public/icons/icon-192.png`, `icon-512.png` (from `favicon.svg`) and `maskable-512.png` (from `app-icon.svg`) |
| Android | Adaptive icon (`mipmap-anydpi-v26/ic_launcher.xml`: `primary` background, the mark as a vector foreground and as the themed icon) and the `mipmap-*/ic_launcher.png` fallbacks |
| iOS | `apps/mobile/ios/Runner/Assets.xcassets/AppIcon.appiconset/` |
| Google Play | `apps/mobile/store/google-play/icon-512.png` and `<ar|en-US>/feature-graphic-1024x500.png` |

Store screenshots are not made from mockups. They are taken from the
finished app, as `apps/mobile/store/google-play/README.md` describes.

## 10. Open points

| Point | State |
|---|---|
| Dark theme | Not designed. Launch is light only unless the owner asks for it |
| Digits and wording | Western digits and the simple wording above are the designer's defaults, shown in the approved screens. The owner has not ruled on them separately |
| Other key screens | Add transaction, transaction list, reports and invoices are not drawn yet. Each work package designs its screens from this file; ask before inventing a new pattern |
| Onboarding and Claude | Drawn and approved by the owner on 2026-12-31: one question to a page, the chat with its cards, and the box "Tell Claude what you spent" on the home page |
