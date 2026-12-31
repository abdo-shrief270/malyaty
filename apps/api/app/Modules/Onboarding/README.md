# Onboarding

The first minute of a new user. A platform module: always on. Contract: `/packages/contracts/openapi/onboarding.yaml`.
The flow is in docs/04-modules-and-onboarding.md §4.

- `POST /onboarding/interpret`: Claude reads a typed answer and gives back whatever answers it found, checked against the
  same rules as the buttons. It saves nothing. Amounts are read by our code (`SpokenMoney`), not by the model.
- `POST /onboarding/complete`: makes the workspace, its accounts with their balances and its modules, all or nothing.
  It works without Claude.

The questions are in the clients: they are fixed, and must appear at once. `onboarding_responses` keeps which answers
were given, without names, amounts or the typed text.
