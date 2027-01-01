# Entitlements

Plans, limits, which modules a workspace has on, and the capabilities the clients build their UI from. A platform module:
always on. Contract: `/packages/contracts/openapi/entitlements.yaml`. Specs: docs/04-modules-and-onboarding.md.

## Is a module on?

`Kernel\Entitlements\ModuleGate` has two answers. Ask the right one:

| Who asks | Use |
|---|---|
| A job, a listener, a record that points at the module (`EntryProjects`) | `enabled()`: the plan, the type of workspace, the workspace's switch |
| Something a person sees or does in the module, outside its own routes | also `pausedMessage() === null` |

The routes of a module need neither: `EnsureModuleEnabled` answers `403 module_disabled` or `503 module_paused` for them.

A super-admin pauses a module for everybody (`module_pauses`, `Admin\Actions\PauseModule`) while something in it is broken.
In the capabilities it is `unavailable` with the reason `paused`, only where it would be on. What the pauses say is part of the
key of the cached capabilities, so every workspace follows at once. Modules that require a paused one stay on.

## How much may a workspace use?

`WorkspaceEntitlements::limit($metric)`: the limit of its plan and what a super-admin gave on top (`workspace_allowances`,
`Admin\Actions\GiveAllowance`), until its last day in the workspace's timezone. Never read `plan()->limit()` for a check or for a
number that somebody sees. `Quota` does it right. `Admin\Support\NearLimit` says the same in SQL for all workspaces at once.

Members see the higher limit and nothing of the allowance: no answer outside the panel, no export and no activity log has it.
A metric whose limit is checked for the first time goes into `Metrics::CHECKED`; only those can be given more.

## Tests

`Testing\Features`: `enable()`, `disable()` and `plan()`.
