# Notifications

What a member is told about: in the app, on their devices (push) and by email (WP-603). A core module, always on, without a
permission. Contract: `/packages/contracts/openapi/notifications.yaml`. It knows no other feature.

## For a new module

One file with the kinds, its texts, and a line in the provider. `Contacts\Support\DueNotifications` is an example with days,
`Invoicing\Support\InvoiceNotifications` one with an event, too,
`Budgets\Support\BudgetNotifications` one whose subject is not for everybody who may see such things.

1. `module.php`: add `'notifications'` to `requires`.
2. `lang/ar/notifications.php` and `lang/en/notifications.php`: `groups.<group>.name` and `.description` for the row of the
   settings, and your sentences. **No amount in them**: they show on a locked phone. The amount goes into `Said::$amount`.
   What somebody typed goes into a sentence through `Support\Name::in()`, so that an Arabic name does not turn an English one around.
3. In `boot()` of the provider:

   ```php
   $this->app->make(NotificationTypes::class)->register(new NotificationType(
       key: 'goal.reached',
       group: 'goals',                         // several kinds can share one
       texts: 'goals::notifications',
       subject: 'goal',
       permission: 'goals.view',               // without it nobody sees the subject
       load: fn (array $ids, User $user) => Goal::query()->visibleTo($user)->whereKey($ids)->get(),
       say: fn (Goal $goal, string $on, string $day) => new Said(title: ..., name: $goal->name, icon: 'target', ...),
       isFor: fn (Goal $goal, string $on, string $today, User $user) => $goal->isReached() && Gate::forUser($user)->allows('update', $goal),
       module: 'goals',
       alsoNeeds: ['goals.update'],            // what isFor asks for, so that nobody is offered a switch for nothing
       order: 50,
   ));
   ```

4. Then either
   - **an event**: a listener dispatches `Jobs\TellMembers($workspaceId, 'goal.reached', $goal->id, $day, $exceptUserId)`, or
   - **a day that comes or passes**: `reminder: Reminder::before(...)` or `Reminder::after(...)`, and no listener. It is asked every
     morning, and it also fills "Coming up" and "Late" of the summaries by email.

The clients need a target `kind` they know (the contract lists them) and nothing else. For a new one: `targetPath()` in `apps/web/layers/notifications`, which
the ids of the service worker (`apps/web/server/utils/pwa.ts`) have to fit, and `targetOf()` in `apps/mobile/lib/features/notifications`.

When something is for one member alone, the subject has to say so and `load` has to leave it out for the others, before anything about it is
read. `TellMembers` asks every member, and a notification that somebody should not have got then says nothing either.

## Rules

- **Ids and days only** are stored. `Support\Telling` makes the text when it is read or sent, as the member, with the rights of
  that moment. What they lost sight of reads "This is not available any more". Who did something is never told.
- **`isFor` is asked twice**: when the notification is made and right before it is sent. So what is paid, skipped or moved by then is not
  sent.
- **Once.** One subject and day is one notification for each person: the unique `dedupe_key`. Sending is claimed in one
  statement (`deliver_at` becomes null), the emails of a day by `last_sent_on`.
- **Hours.** Push and email go out from 9:00 to 21:00 of the workspace. What comes at night waits in `deliver_at`.
- **Old things.** Only what became late in the last 3 days is told.
- **Listeners do not break anything**: they queue `TellMembers`. Only Attachments tells inside its own transaction, and says why.
- Support that acts as a member marks nothing as read and changes no choice.

## What runs when

`notifications:run` is scheduled every hour. In the workspaces where it is 8:00 it makes the reminders and deletes what is older than 90
days; where it is 9:00 and somebody has an email on it queues the emails. The runs of the next two hours do the same, for when one
was missed: a reminder and an email of a day are made once. `--all` makes the reminders of every workspace now.

## Email

Off until a member asks. One email for all of a morning, and summaries of the week (on Saturday, as the reports count it) and of the
month (on the 1st) about the one that ended. Only to confirmed addresses. All of them together stop at
`NOTIFICATIONS_DAILY_EMAILS` (40) for a day in UTC, and one person's in all their workspaces at `daily_emails_each` (3): what is over that is dropped from
email only, with a line in the log. A second try of the same email is not counted again.
Each has a signed link (`Support\StopLink`) to `/emails/stop` on the API's address, which stops that kind and nothing else, and headers for
the button of the mail program.

## Push

`push_devices` belong to a person and to the session or token that registered them, and end with it: always read them through
`live()`. The address and the keys are encrypted. An address that the service calls gone is deleted; all other trouble is tried
again. Exceptions never name an address or a text.

On a shared computer the next person must not read the last one's bills. So a browser keeps push without a session only while its
person stays signed in there (the "remember me" cookie, `remembered_until`). Otherwise push stops when the session has run out, which
nothing announces: it shows in `last_seen_at`. `is_lasting` tells the client.

- **Browsers** (`Push\WebPush`): VAPID keys from `php artisan notifications:keys`. Only the push services in
  `Push\WebPushAddress` are called, without following a redirect.
- **The phone app** (`Push\Fcm`): Firebase HTTP v1 with a service account.

Without their settings a kind is not offered (`GET /push-config`) and nothing fails.

## Settings

`config/notifications.php`: `NOTIFICATIONS_DAILY_EMAILS`, `WEB_PUSH_PUBLIC_KEY`, `WEB_PUSH_PRIVATE_KEY`, `WEB_PUSH_SUBJECT`,
`FCM_SERVICE_ACCOUNT`, `FCM_SENDER_ID`, `FCM_API_KEY`, `FCM_ANDROID_APP_ID`, `FCM_IOS_APP_ID`. How to get them: `infra/deploy/README.md`,
"Notifications on devices".
