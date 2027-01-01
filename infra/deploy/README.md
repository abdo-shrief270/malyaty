# A release of Malyaty, and what a server needs for it

The server's tools live in the owner's private repository `infrastructure`. They read this folder from the release itself; nothing is
copied to a server by hand. What they do: the keys, the settings, the backups, the restore, the alarms and the way back.

| File | Purpose |
|---|---|
| `compose.yaml` | the stack: `entry` (the website, and the API behind it), `app` (Laravel on FrankenPHP), `horizon`, `scheduler`, `postgres`, `redis` |
| `release.conf` | what the tools read: where the database is, how its changes are run, the address that says "ready" |
| `compose.env.example`, `app.env.example` | every setting's name, with a note above the secrets. The values lie in `infrastructure`, the secret ones locked |
| `images.conf` | the images of a release, and the public values that the website's build needs |
| `web.Dockerfile`, `Caddyfile` | the entry's image: Caddy with the static build of the web app |
| `conf/postgres-init.sh` | the database's first start: the role `malyaty`, which is not a superuser, and its database |
| `release.Dockerfile` | packs these files into the small release bundle |
| `tests/entry.sh` | starts the entry behind a stand-in for the front door (`.github/workflows/images.yml`) |

`tools/release/` and `.github/workflows/release.yml` are copies of the templates in `infrastructure`: a change is made there first.

## To release

1. Merge `develop` into `main` and wait for its checks.
2. Actions → **Release** → Run workflow, on `main`: "release a version", and the version (`v1.2.0`).

The workflow asks whether this may be done (the owner, `main`, green checks, a version that is newer), builds the images once,
and starts the server's job with a key that can start only `deploy`, `back` and `status`. The server takes a quick copy of the
database, runs its changes, starts the new version and asks `https://<api>/ready` until it names that version with a well database
and cache. If it does not, the version before comes back by itself. At the end the version gets its tag.

**Go back:** the same button, "go back to the version before". The database is not taken back. So a migration only adds; what the
version before still uses is removed one release later.

**Settings:** changed in `infrastructure`, and applied with its button "apply settings".

## Backups

Every night: the database and the uploaded files, locked on the server before they leave it. The privacy policy says that they are
gone after **30 days**; the bucket's own rule does that. A restore test runs every month by itself, and its failure rings.

After a restore, run `php artisan account:purge` in the `app` container before people come back: the backup may still hold people who
are gone (`apps/api/app/Modules/AccountData/README.md`).

## Email

`app.env.example` is set for [Resend](https://resend.com). Any other provider with SMTP works with its own `MAIL_*` values.

The port in the example is 2465, not 465: some hosts block 25 and 465 for new servers
([Hetzner](https://docs.hetzner.com/cloud/servers/faq) does), and nothing would be sent.

1. In Resend, add the site's `<domain>` (a sub-domain is fine) and the DNS records it shows: `MX` and `TXT` on
   `send.<domain>`, `TXT` on `resend._domainkey.<domain>`. Add a `TXT` on `_dmarc.<domain>` with `v=DMARC1; p=none;`, and change
   it to `p=quarantine` once mails arrive well.
2. Leave open and click tracking off: click tracking sends every link through another address, and these links are as good as
   a password.
3. Create an API key with *Sending access* for this domain only and put it into `MAIL_PASSWORD`. `MAIL_FROM_ADDRESS` is on the
   same domain.
4. Apply the settings (above), then register with an address of your own.

**The free plan** sends [100 emails a day (UTC) and 3,000 a month](https://resend.com/pricing.md). Each sign-up, invitation,
new password, finished copy of the data and deleted account is one email. When the day is used up, a waiting email is tried for 14
minutes and then counts as failed. Nothing tells you that yet: look at Horizon. After midnight UTC, `php artisan queue:retry all` in the `app` container sends what failed; a link for a new password (60 minutes) is too old by then. If this happens more than once, it is time
for the paid plan.

Notifications and summaries by email are off until somebody asks for them, and take at most `NOTIFICATIONS_DAILY_EMAILS` (40) of a
day's emails, and at most 3 for one person. What is over that is left out, with a line in the log, and is not sent later. It is always in the app.

## Notifications on devices

Optional. Without these values the list in the app and the emails work, and push is not offered.

**Browsers**

1. Run `php artisan notifications:keys` in the `app` container, once. With a new pair every browser has to ask again.
2. Put the two lines it prints into `WEB_PUSH_PUBLIC_KEY` and `WEB_PUSH_PRIVATE_KEY`, and `mailto:` with an address of yours into
   `WEB_PUSH_SUBJECT`. Until then the private key is `null`. Apply the settings (above).
3. In the app, open Settings, Notifications, turn push on and send a try. On an iPhone this needs the app on the home screen.

**The phone app**

1. In the [Firebase console](https://console.firebase.google.com) make a project (without Analytics) and add the Android and the
   iOS app with the ids they have in the stores.
2. For iPhones: in the Apple developer account, Keys, make a key with *Apple Push Notifications service*, and upload it in Firebase under
   Project settings, Cloud Messaging.
3. Project settings, General: the web API key is `FCM_API_KEY`, and each app shows its id, `FCM_ANDROID_APP_ID` and `FCM_IOS_APP_ID`. Cloud Messaging
   shows the sender id, `FCM_SENDER_ID`. None of these is secret. Leave `FCM_IOS_APP_ID` empty until an iPhone build with push is
   in the store (`docs/store-release.md`, "Push on iPhones"): with it the app offers push on iPhones.
4. Project settings, Service accounts: make a new private key. Put the file in one line into `FCM_SERVICE_ACCOUNT` (`base64 -w0 < file.json`) and
   delete the file. It can send to every phone. Until then the value is `null`.

The server must reach `fcm.googleapis.com`, `oauth2.googleapis.com`, `*.push.services.mozilla.com`, `*.push.apple.com` and
`*.notify.windows.com` with https.

## Claude

The chat and the typed answers of the onboarding use the Claude API. Without a key both are hidden.

1. In the [Claude Console](https://platform.claude.com), make a workspace for this app with a monthly spend limit, and an API key in it.
2. Put the key into `ANTHROPIC_API_KEY` and apply the settings (above). Until then its value is `null`.
3. Open the app, agree, and write "I paid 50 for coffee". A card appears after some seconds.

The model set in the app needs an organization with 30 days of data retention at Anthropic. Costs and the other settings:
`apps/api/app/Modules/Ai/README.md`.

## The first super-admin

The super-admin panel is at `https://<domain>/admin`. Nobody has it by default and no page or endpoint gives it: it is
granted by email address on the server.

1. The person registers in the web app like everybody else and confirms their email address from the email. This needs
   a real email provider: with `MAIL_MAILER=log` nothing is sent.
2. They switch on two-factor authentication in the app's security settings.
3. On the server, as root:

   ```bash
   docker exec -it malyaty-app-1 php artisan admin:grant person@example.com
   ```

The command refuses an address that is not confirmed and, where `ADMIN_REQUIRE_TWO_FACTOR` is on (production, unless
switched off), a user without two-factor authentication. Where it is off, the command only warns. The next ones are
granted the same way; `admin:revoke <email>` takes it away, from the next request on. Both are in the panel's audit
log.

| Setting in `app.env` | Not set or empty | What it does |
|---|---|---|
| `ADMIN_REQUIRE_TWO_FACTOR` | on where `APP_ENV=production` | refuses super-admins without two-factor authentication |
| `ADMIN_IMPERSONATION_MINUTES` | `30` | how long a super-admin may act as a user, for support |
| `ADMIN_IMPERSONATION_REDIRECT_TO` | `/app` | the page of the web app that opens then |

### Once, after a certain release

In the `app` container:

| After the release with | Run | Why |
|---|---|---|
| Exchange rates (WP-101) | `php artisan currency:fetch-rates --from=<first day needed>` | The daily job only adds new days: a transaction in a foreign currency dated before the first one has no rate. The server must reach `api.frankfurter.dev` |
| Categories (WP-103) | `php artisan categories:seed-defaults` | Workspaces that exist already get their default categories; new ones get them when they are created |

## Notes

- The logs leave out what people recorded: the app removes the values from database errors, and Postgres runs with
  `log_error_verbosity=terse`.
- The address of a calendar feed (`/api/v1/ics/<token>`) opens it for whoever has it. Nothing here keeps an access log, and both
  Caddys (the entry, and FrankenPHP in the app) take the token out of the errors they log. **The server's front door must do
  the same**: no access log for `API_HOST`, or one without the part after `/ics/`. So must a CDN that is put before it.
- No container has a port on the server. The entry is reached by the front door only; Postgres, Redis and the app only inside
  Malyaty's own network.
- Laravel trusts `X-Forwarded-For` from that network and from the one the entry shares with the front door
  (`TRUSTED_PROXIES`), so rate limits see the visitor.
- The web app signs in with a session cookie for `<domain>` and what is below it (`SESSION_DOMAIN` in `compose.yaml`), so
  `API_HOST` must be below `SITE_HOST`. On a sub-domain the cookie stays away from the other sites of the same domain.
- The images carry the addresses of production: a staging server will need its own build of the website.
- The memory limits add up to 4.1 GB: Postgres 1.5 GB, app and Horizon 768 MB each, Redis 512 MB, scheduler 384 MB, entry 256 MB.
- What the server's alarms do not see yet: jobs that failed in a queue, and errors in the application's log.
