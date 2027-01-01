# Opening the web app to the public

The MVP is what Waves 0 and 1 built (`docs/05-work-packages.md`), on the web first. The phone apps follow after a try on
real phones. This is the list for the person who runs the service. Everything the code can do is done.

## Before the first deploy

- [ ] **Domain.** Point `<domain>` and `api.<domain>` at the server. `<domain>` can be a sub-domain of one you have.
- [ ] **Server.** One that has the tools of the private repository `infrastructure`; Malyaty takes up to 4.1 GB of its memory
      (`infra/deploy/README.md`). The country it
      stands in matters for the permit below, so decide the two together.
- [ ] **Email.** Without it nobody can confirm an address, reset a password or accept an invitation. The setup is made for
      Resend, whose free plan sends 100 emails a day (`infra/deploy/README.md`, "Email").
- [ ] **GitHub environment `production`** with its variables and the release key (`.github/workflows/release.yml` names them).

## Before people sign up

- [ ] **Backups.** A bucket at another company than the server's, and one restore that worked (`infra/deploy/README.md`, "Backups").
- [ ] **Alarms.** The server's own alarms in Telegram, and a check from outside that asks `https://api.<domain>/ready` every few minutes.
- [ ] **Privacy policy and terms.** Read both as your own promise, with a lawyer if you can. They are in
      `apps/web/layers/site/i18n/locales`. They name you through `OPERATOR_NAME` and `CONTACT_EMAIL`.
- [ ] **Egypt's data protection law (151 of 2020).** Its regulations took effect in November 2025 with a year to comply. As we
      read the summaries of [Baker McKenzie](https://connectontech.bakermckenzie.com/egypt-important-data-protection-update/) and
      [Mamen Law Firm](https://www.mamenlawfirm.com/articles/egypt-data-protection-executive-regulations-compliance.html):
      financial data is sensitive data; who controls it needs a licence from the Personal Data Protection Center and a
      registered data protection officer; keeping it on a server abroad needs a permit; a breach is reported within 72 hours.
      This is not legal advice: ask a lawyer what applies to you before the first sign-up.
- [ ] **The first super-admin** (`infra/deploy/README.md`), with two-factor authentication.
- [ ] **A first try yourself** on the real address: register, confirm the email, add an account and a transaction with a photo,
      invite a second person, take a copy of the data, delete the second account. Once on an iPhone (Safari) too. On both kinds of
      phone, choose "Install the app" in the menu and open it from the new icon.
- [ ] **Exchange rates.** After the first evening (17:00 UTC), look whether the rates of the day are there. The source was
      never tried from the machine where this was built.

## To release

Merge `develop` into `main`, wait for its checks, then press **Release** (Actions → Release → Run workflow).

## Claude in the app

The chat and the typed answers of the first questions appear only when the server has `ANTHROPIC_API_KEY`
(`infra/deploy/README.md`, "Claude"). Without it the first questions work with taps, and nothing else changes. Before the key is
set in production: a spend limit in the Claude Console, and a reading of the new lines about Anthropic in the privacy policy by
whoever answers for it.

## Notifications on devices

Reminders and notifications are in this release: the list in the app and the emails work by themselves. Push appears once the
person who runs the service has put the keys on the server (`infra/deploy/README.md`, "Notifications on devices"). Until then the
app does not offer it:

- [ ] **Browsers**: `php artisan notifications:keys` makes the pair of keys, once. Then try it on a real Android phone, and on an
      iPhone with the app on the home screen, which is the only way iOS allows it.
- [ ] **Phone app**: a Firebase project, and for iPhones Apple's push key in it.
- [ ] **Privacy policy**: it says that push goes through Google, Mozilla, Apple or Microsoft, whichever the device belongs to. They see the
      address of the device; what browsers get is encrypted, what the phone app gets is not for Firebase. The names of bills and people can be
      in it, amounts never. Read that line, as with the rest of the page.
- [ ] **Emails**: notifications take 40 of the 100 emails a day at most. Raise `NOTIFICATIONS_DAILY_EMAILS` with the mail plan.

## Not in this release

Loans and gam'eya, budgets, invoicing, credit cards, imports, the public API and the phone apps.
The public pages say so. Before the apps go to the stores, `apps/mobile/store` and the listing texts need another look: they
describe the full product (`docs/store-release.md`).
