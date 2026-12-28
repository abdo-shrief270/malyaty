# Production and staging deployment

The same files run staging and production, each on its own server (or its own folder and hosts).

| File | Purpose |
|---|---|
| `compose.yaml` | the stack: `caddy` (edge, TLS), `app` (Laravel on FrankenPHP), `horizon`, `scheduler`, `postgres`, `redis` |
| `compose.shared-host.yaml` | override for a server that already runs another app's edge proxy on port 443 |
| `Caddyfile` | the two hosts: the API and the site (marketing pages, `/app` and `/admin`); baked into the edge image |
| `web.Dockerfile` | the edge image: Caddy + the web app's static build for one environment |
| `postgres-init.sh` | first start: the non-superuser `malyaty` role and its database |
| `deploy.sh` | runs on the server for each release: pull, migrate, start, wait for health |
| `env/*.example` | the two settings files on the server |

Images (GHCR, tagged with the commit SHA): `malyaty-api`, and `malyaty-web` per environment.
`.github/workflows/images.yml` builds both on every change to their inputs; `deploy.yml` pushes them and deploys:
staging on every push to `main` (once the repository variable `STAGING_DEPLOY` is `true`), production on a `v*` tag
after approval.

Backups, the restore check and the alarm are in [`infra/ops`](../ops/README.md). Set them up before people sign up.

**Size.** For the start, one server with 2 CPUs, 4 GB of memory and 40 GB of disk. The database, the uploaded files and the
logs share the disk (logs: 100 MB for each container at most). `host-alert.sh` says when it is time for more.

## One-time server setup

As root on a fresh Ubuntu 24.04 server:

1. **User and SSH:** create `deploy` and add the deploy public key to `/home/deploy/.ssh/authorized_keys`. Put
   `PasswordAuthentication no`, `KbdInteractiveAuthentication no` and `PermitRootLogin prohibit-password` into
   `/etc/ssh/sshd_config.d/00-malyaty.conf` (the first value wins, and the host's image may bring a file of its own there);
   restart `ssh`. Root keeps its key: `deploy` has no `sudo`, and the backups are set up as root.
2. **Firewall:** `ufw allow 22,80,443/tcp && ufw allow 443/udp && ufw enable`.
   `apt install fail2ban unattended-upgrades`.
3. **Docker:** install Docker Engine and the Compose plugin from Docker's apt repository; `usermod -aG docker deploy`.
4. **Folders:** `mkdir -p /srv/malyaty/files && chown -R deploy: /srv/malyaty && chown 33:33 /srv/malyaty/files`
   (uploaded files belong to the app container's user, `www-data`).
5. **Settings:** copy `env/compose.env.example` to `/srv/malyaty/.env` and `env/app.env.example` to
   `/srv/malyaty/app.env`, fill them in, then `chmod 600` and `chown deploy:` both. Generate each password on the
   server with `openssl rand -base64 36`, a separate value for each. `APP_KEY` is `base64:` followed by
   `openssl rand -base64 32`. Keep a copy of every value in a password manager.
6. **Registry access:** the images are private by default. Create a GitHub token with `read:packages` only, then as
   `deploy`: `docker login ghcr.io -u <github-user>`.
7. **DNS:** `<domain>` is the address of the site: a domain, or a sub-domain of one you have (`money.example.com`). The API
   is directly below it. A records for `<domain>` and `api.<domain>` pointing at the server. No AAAA records: the stack's
   network has no IPv6, so every IPv6 visitor would show up as one address and share one rate limit. Caddy gets the
   certificates on first start. Other addresses that lead to the site, such as `www.<domain>`, are optional: a record for each, and `REDIRECT_HOSTS` in `.env`.
   **At Cloudflare** set both records to *DNS only* (grey cloud). Its free certificate does not reach
   `api.money.example.com` ([only the first level below the domain](https://developers.cloudflare.com/ssl/edge-certificates/universal-ssl/limitations)),
   and the rate limits would see Cloudflare's addresses instead of the visitors'.
8. **GitHub environment** (`staging`, `production`; Settings → Environments): variables `API_HOST`
   (`api.<domain>`), `SITE_HOST` (`<domain>`), `CONTACT_EMAIL` (where people write to) and `OPERATOR_NAME` (the person or
   company that runs the service, as the privacy policy and the terms name them); production does not deploy without the
   last two. Secrets `DEPLOY_HOST`, `DEPLOY_USER` (`deploy`), `DEPLOY_SSH_KEY`
   (a key used only for deploys) and `DEPLOY_KNOWN_HOSTS` (from `ssh-keyscan <host>`). Give `production` required
   reviewers and limit it to `v*` tags.
9. **Email:** see below. Without it nobody can confirm an address, reset a password or accept an invitation.
10. **First deploy:** set the repository variable `STAGING_DEPLOY` to `true` and re-run the latest **Deploy**
   workflow (staging), or push a `v*` tag (production).

Until the variables and secrets exist, the deploy jobs say what is missing and stop without failing.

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
4. `docker compose up -d`, then register with an address of your own.

**The free plan** sends [100 emails a day (UTC) and 3,000 a month](https://resend.com/pricing.md). Each sign-up, invitation,
new password, finished copy of the data and deleted account is one email. When the day is used up, a waiting email is tried for 14
minutes and then counts as failed, and the alarm says so. After midnight UTC, `docker compose exec app php artisan queue:retry
all` sends what failed; a link for a new password (60 minutes) is too old by then. If this happens more than once, it is time
for the paid plan.

## The first super-admin

The super-admin panel is at `https://<domain>/admin`. Nobody has it by default and no page or endpoint gives it: it is
granted by email address on the server.

1. The person registers in the web app like everybody else and confirms their email address from the email. This needs
   a real email provider in `app.env`: with `MAIL_MAILER=log` nothing is sent.
2. They switch on two-factor authentication in the app's security settings.
3. As `deploy`, in `/srv/malyaty`:

   ```bash
   docker compose exec app php artisan admin:grant person@example.com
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

After a change to `app.env`: `docker compose up -d`.

## Shared host (behind another app's edge proxy)

When the server already runs another app whose edge proxy owns port 443, Malyaty runs without public ports and that
edge forwards the Malyaty hosts to it.

1. **Edge network**, once, as root: `docker network create --subnet 172.31.241.0/24 malyaty-edge`
2. **The other app's edge joins it and forwards the Malyaty hosts.** In that app's Compose file, add the external
   network `malyaty-edge` to its edge service; in its Caddyfile, add:

   ```caddyfile
   api.example.com, example.com {
   	request_body {
   		max_size 30MB
   	}
   	reverse_proxy malyaty-edge:80
   }
   ```

3. **In `/srv/malyaty/.env`:** `COMPOSE_FILE=compose.yaml:compose.shared-host.yaml`. If the other app's networks
   overlap `172.31.240.0/24` (Malyaty's network) or `172.31.241.0/24` (the edge network), set `NETWORK_SUBNET` /
   `EDGE_SUBNET` to free ranges. Names in `REDIRECT_HOSTS` need `http://` in front here. If another Postgres already uses port 5432 on the host, set `POSTGRES_HOST_PORT`.

The override also caps memory: Postgres 1.5 GB, app and Horizon 768 MB each, Redis 512 MB, scheduler 384 MB, Caddy
256 MB.

## What a deploy does

`deploy.sh <environment> <sha> <web-tag>` sets the image tags in `.env`, pulls the images, starts Postgres and Redis,
runs `php artisan migrate --force` in a one-off container, then `docker compose up -d --wait` (it waits for the API's
health check) and checks `https://<api>/up` through Caddy.

Rollback: re-run the **Deploy** workflow for the previous tag, or on the server:

```bash
bash /srv/malyaty/deploy.sh production <previous-sha> <previous-sha>-production
```

A migration that changed data needs a database snapshot taken before the release.

### Once, after a certain release

| After the release with | Run in `/srv/malyaty` | Why |
|---|---|---|
| Exchange rates (WP-101) | `docker compose exec app php artisan currency:fetch-rates --from=<first day needed>` | The daily job only adds new days: a transaction in a foreign currency dated before the first one has no rate. The server must reach `api.frankfurter.dev` |
| Categories (WP-103) | `docker compose exec app php artisan categories:seed-defaults` | Workspaces that exist already get their default categories; new ones get them when they are created |

## Notes

- The logs leave out what people recorded: the app removes the values from database errors, and Postgres runs with
  `log_error_verbosity=terse`.
- Only Caddy publishes ports to the internet. Postgres listens on the server's loopback address only; Redis and the
  app are reachable only inside the Compose network.
- Laravel trusts `X-Forwarded-For` from the Compose network only (`TRUSTED_PROXIES`), so rate limits see the client.
- The web app signs in with a session cookie for `<domain>` and what is below it (`SESSION_DOMAIN` in `compose.yaml`), so
  `API_HOST` must be below `SITE_HOST`. On a sub-domain the cookie stays away from the other sites of the same domain, which
  is why the API is not beside it (`money-api.example.com`).
- Staging uses the production images with `APP_ENV=staging`. Never put real data on staging.
