# Opening the web app to the public

The MVP is what Waves 0 and 1 built (`docs/05-work-packages.md`), on the web first. The phone apps follow after a try on
real phones. This is the list for the person who runs the service. Everything the code can do is done.

## Before the first deploy

- [ ] **Domain.** Point `<domain>` and `api.<domain>` at the server. `<domain>` can be a sub-domain of one you have.
- [ ] **Server.** Ubuntu 24.04, 2 CPUs, 4 GB of memory, 40 GB of disk, or one that already runs other
      projects ("Shared server" there). Set it up as in `infra/prod/README.md`. The country it
      stands in matters for the permit below, so decide the two together.
- [ ] **Email.** Without it nobody can confirm an address, reset a password or accept an invitation. The setup is made for
      Resend, whose free plan sends 100 emails a day (`infra/prod/README.md`, "Email").
- [ ] **GitHub environment `production`** with its variables and secrets (`infra/prod/README.md`, step 8), and yourself as the
      required reviewer. The same for `staging` if you want one.

## Before people sign up

- [ ] **Backups.** A bucket at another company than the server's, an `age` key that stays off the server, and the cron lines
      (`infra/ops/README.md`). Restore one backup on the server to see that it works.
- [ ] **Alarms.** The webhook of `host-alert.sh`, and a check from outside that asks `https://api.<domain>/up` every few minutes.
- [ ] **Privacy policy and terms.** Read both as your own promise, with a lawyer if you can. They are in
      `web/layers/site/i18n/locales`. They name you through `OPERATOR_NAME` and `CONTACT_EMAIL`.
- [ ] **Egypt's data protection law (151 of 2020).** Its regulations took effect in November 2025 with a year to comply. As we
      read the summaries of [Baker McKenzie](https://connectontech.bakermckenzie.com/egypt-important-data-protection-update/) and
      [Mamen Law Firm](https://www.mamenlawfirm.com/articles/egypt-data-protection-executive-regulations-compliance.html):
      financial data is sensitive data; who controls it needs a licence from the Personal Data Protection Center and a
      registered data protection officer; keeping it on a server abroad needs a permit; a breach is reported within 72 hours.
      This is not legal advice: ask a lawyer what applies to you before the first sign-up.
- [ ] **The first super-admin** (`infra/prod/README.md`), with two-factor authentication.
- [ ] **A first try yourself** on the real address: register, confirm the email, add an account and a transaction with a photo,
      invite a second person, take a copy of the data, delete the second account. Once on an iPhone (Safari) too.
- [ ] **Exchange rates.** After the first evening (17:00 UTC), look whether the rates of the day are there. The source was
      never tried from the machine where this was built.

## To release

Merge `develop` into `main`, then push a tag `v1.0.0` and approve the `production` job.

## Not in this release

Scheduled items, budgets, invoicing, credit cards, notifications, onboarding, imports, AI, the public API and the phone apps.
The public pages say so. Before the apps go to the stores, `mobile/store` and the listing texts need another look: they
describe the full product (`docs/store-release.md`).
