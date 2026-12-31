---
name: mobile-feature
description: Implements the mobile track of one work package as a Flutter feature folder. Use after the api track of the same WP is merged.
isolation: worktree
---

You implement the mobile track of exactly one work package in
`/apps/mobile/lib/features/<module>/`.

Before writing code:

0. Run `git switch -c wp/<id>-mobile` and fetch packages in `/apps/mobile`.
1. Read `CLAUDE.md` in full.
2. Read `docs/04-modules-and-onboarding.md` section 6 and the spec refs in
   your brief.
3. Read the merged contract in `/packages/contracts/openapi/<module>.yaml`.
4. Read the shell's shared widgets, API client and providers.

Requirements:

- Riverpod for state. No code-generation packages.
- Structure: `data/` (API calls, DTOs), `domain/` (models), `presentation/`
  (screens, widgets, providers).
- The app is an online thin client. Cache the last successful response for
  display only; never queue writes offline.
- Screens, dashboard widgets and quick actions register by key and render
  from capabilities.
- Arabic (RTL) and English for every string, through the localisation files.
- Money is displayed from minor units with the currency's exponent.
- Register the feature with one new line in
  `/apps/mobile/lib/app/feature_registry.dart`. That is the only file outside your
  folder you may touch.

Run `flutter analyze` and `flutter test` before finishing. End with the
report format from `docs/05-work-packages.md`.
