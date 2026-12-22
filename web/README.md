# Web

Nuxt 4 (Vue 3.5, Tailwind v4, pnpm, Node 22). One app serves the marketing pages at `/` and the product under `/app`.
Arabic is the default language and has no prefix; English lives under `/en`.

This is the scaffold (WP-000): a home page and a placeholder for the product. The web shell (WP-005) adds sign-in,
design tokens and the navigation that renders from `GET /me/capabilities`. Each module then ships as a Nuxt layer in
`layers/<module>/` with its own `pages/`, `components/`, `composables/` and `i18n/`; layers there are registered
automatically.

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
| `pnpm test:e2e` | Playwright smoke test of the build (run `pnpm build` first; `E2E_BASE_URL` points it at a deployed site) |

## How it is built and served

The site is generated to static files. The marketing pages are pre-rendered for search engines; everything under
`/app` renders in the browser only and starts from `200.html`. Production serves the files from the edge Caddy image
(`infra/prod`); `scripts/serve-static.mjs` does the same locally and in CI.

Two settings are fixed at build time: `NUXT_PUBLIC_API_BASE` (the API's URL) and `NUXT_PUBLIC_SITE_URL` (this site's
public URL, for canonical and alternate-language links).

## Rules that tests enforce

- Every i18n key exists in both `i18n/locales/ar.json` and `en.json` (`tests/unit/i18n-parity.test.ts`).
- The product name is never written in code or templates: use the `app.name` key.
- Use logical CSS properties (`ms-`, `me-`, `ps-`, `pe-`) so right-to-left works without overrides.
