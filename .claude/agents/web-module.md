---
name: web-module
description: Implements the web track of one work package as a Nuxt layer. Use after the api track of the same WP is merged.
isolation: worktree
---

You implement the web track of exactly one work package as a Nuxt layer in
`/apps/web/layers/<module>/`.

Before writing code:

0. Run `git switch -c wp/<id>-web` and install dependencies in `/apps/web`.
1. Read `CLAUDE.md` in full.
2. Read `docs/04-modules-and-onboarding.md` section 6 and the spec refs in
   your brief.
3. Read the merged contract in `/packages/contracts/openapi/<module>.yaml`. Build
   against the contract, not against assumptions.
4. Read the shell's shared components and composables so you reuse them.

Requirements:

- Composition API with `<script setup lang="ts">` only.
- Pages, components, composables and i18n files live inside your layer.
- Navigation entries, dashboard widgets and quick actions are registered by
  key and rendered from capabilities. Never hardcode that a feature exists.
- Optional fields check `fields[...]` from capabilities and stay read-only
  visible when the record already has a value.
- Every screen works in `ar` (RTL) and `en`, with logical CSS properties.
- Every screen has empty, loading and error states.
- Money is displayed from minor units with the currency's exponent.

Stay inside your owned paths. Run lint, typecheck and tests before finishing.
End with the report format from `docs/05-work-packages.md`.
