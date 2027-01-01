# Store releases

The button **Store release** sends the mobile app (`com.malyaty.app`, `mobile/`) to testers. A `v*` tag that a person pushes does
it too, once the repository variable `STORE_RELEASE` is `true`. The tag that the **Release** button makes does not: GitHub starts
no workflow for a tag that a workflow made.

| Workflow | When | What |
|---|---|---|
| `store-release.yml` (**Store release**) | `v*` tag, or by hand (choose platforms and track) | Calls the two release workflows below: Android → Google Play closed testing (`alpha`), iOS → TestFlight |
| `mobile-release.yml` (**Mobile release**) | by hand, or from Store release | Signed App Bundle or APK; optional upload to a Play track |
| `mobile-ios-release.yml` (**Mobile iOS release**) | by hand, or from Store release | Signed IPA; TestFlight, or `submit: app_store_review` to send a version to App Review |
| `store-listing.yml` (**Store listing**) | by hand | Texts, category, age rating, review information and screenshots, in Arabic and English, from `apps/mobile/store/listing.json` |
| `store-tools.yml` (**Store tools**) | on changes to `tools/store` or `apps/mobile/store` | Tests and a dry run of the listing |
| `mobile-build.yml` (**Mobile build**) | pull requests that touch the native projects | Compiles Android and iOS unsigned, so a broken build shows before a release |

Going live stays a deliberate step: Play Console → the closed release → **Promote release** → Production, and the iOS
release workflow with `submit: app_store_review`.

**Versions.** The version name comes from `apps/mobile/pubspec.yaml` (`version: 1.2.0+…`); bump it before tagging once the
previous version is live (the App Store refuses new builds for a released version). The build number is the minutes
since 2026-01-01 UTC, so it grows across all the workflows above.

## Secrets and variables

Set them under Settings → Secrets and variables → Actions, or on the `production` environment where noted. None is
set yet.

| Name | Kind | Needed for |
|---|---|---|
| `STORE_RELEASE` | repository variable (`true`) | lets a `v*` tag release to the stores |
| `API_HOST` | `production` (and `staging`) environment variable | every build: the API the app talks to |
| `ANDROID_KEYSTORE_BASE64`, `ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_ALIAS`, `ANDROID_KEY_PASSWORD` | secrets | Android signing |
| `PLAY_SERVICE_ACCOUNT_JSON` | secret | every Google Play upload, and Store listing |
| `APP_STORE_CONNECT_KEY_ID`, `APP_STORE_CONNECT_ISSUER_ID`, `APP_STORE_CONNECT_KEY_P8` | secrets | iOS builds, signing, TestFlight, Store listing |
| `IOS_CERTIFICATE_PRIVATE_KEY` | secret | iOS signing |
| `CONTACT_EMAIL` | repository variable, optional | the support email on the Play listing |
| `STORE_REVIEW_CONTACT_FIRST_NAME`, `STORE_REVIEW_CONTACT_LAST_NAME`, `STORE_REVIEW_CONTACT_PHONE`, `STORE_REVIEW_CONTACT_EMAIL`, `STORE_REVIEW_DEMO_LOGIN`, `STORE_REVIEW_DEMO_PASSWORD`, `STORE_REVIEW_NOTES` | secrets | App Review information. Optional for Store listing; required (all but the notes) for `submit: app_store_review`. The phone is written as `+20 10 …` |
| `ERROR_TRACKING_DSN` | secret, optional | crash reports |

**The Android upload key**, made once and kept safe (losing it means asking Google to reset it):

```bash
keytool -genkeypair -v -keystore malyaty-upload.jks -keyalg RSA -keysize 2048 -validity 10000 -alias upload
base64 -w0 malyaty-upload.jks     # the value of ANDROID_KEYSTORE_BASE64
```

**The iOS certificate key**, made once: `ssh-keygen -t rsa -b 2048 -m PEM -f ios_cert_key -q -N ""`, then paste the
contents of `ios_cert_key` into `IOS_CERTIFICATE_PRIVATE_KEY`. The first iOS run creates the distribution certificate
and the App Store profile from it; later runs reuse them.

## One-time setup in the store accounts

### Google Play Console

1. **Create the app**: Malyaty, default language Arabic, free. The package name `com.malyaty.app` is fixed by the
   first upload and can never change.
2. **Service account for the API**: Google Cloud console → a project → enable *Google Play Android Developer API* →
   IAM → Service accounts → create one → Keys → JSON. Play Console → Users and permissions → Invite new users → the
   service account's email → add the app with *Release apps to testing tracks*, *Release to production, exclude
   devices, and use Play App Signing* and *Manage store presence*. Put the whole JSON file in the
   `PLAY_SERVICE_ACCOUNT_JSON` secret.
3. **Closed testing**: Testing → Closed testing → the default track *Closed testing - Alpha* (the workflows upload to
   `alpha`) → Testers → your email list. A personal developer account needs 12 testers opted in for 14 days before
   Production access can be requested, so start this early.
4. **App content**: privacy policy, app access (a synthetic test account), ads (none), content rating, target
   audience, financial features declaration, data safety, government app (no); and the category (Finance) under Store
   settings. `apps/mobile/store/google-play/README.md` keeps the answers, also what the photos and files people attach, what they
   send to Claude (Anthropic) and the microphone mean for data safety.
5. **First upload**: until the app has a published release, Play accepts only `draft` releases from the API. The
   release workflow handles this: when Play refuses a `completed` release it uploads the same bundle again as a
   draft, so a tag still succeeds. Open the draft in Play Console and roll it out (the first one also enrols the app
   in Play App Signing). If Play refuses the API upload for a brand-new app, upload that run's `.aab` artifact by
   hand once.
6. **Store listing** (store `google_play`) pushes the texts and images in both languages.

### App Store Connect

1. **App record**: Certificates, Identifiers & Profiles → Identifiers → register `com.malyaty.app`; App Store Connect
   → Apps → New App (iOS, primary language Arabic, that bundle ID, a new SKU), then add English as a second language.
2. **API key**: Users and Access → Integrations → App Store Connect API → a key with the *App Manager* role. Its Key
   ID, the Issuer ID above the list and the downloaded `.p8` file are the three `APP_STORE_CONNECT_*` secrets.
3. **TestFlight**: an internal testing group with the testers and *automatic distribution* on, so every uploaded
   build reaches them after processing. External groups need Beta App Review for the first build of a version.
4. Export compliance is already answered in `Info.plist` (`ITSAppUsesNonExemptEncryption` false), so builds don't
   wait for the encryption question.
5. **Store listing** (store `app_store`) sets the category, age rating, texts, copyright, review information and
   screenshots. An iOS release with `submit: app_store_review` does all of it itself before the build and stops at
   once when a `STORE_REVIEW_*` value or a screenshot is missing.
6. **Not in Apple's API, so by hand once**: App Privacy (Publish; answers in `apps/mobile/store/app-store/README.md`,
   also for what people send to Claude and for the microphone),
   Pricing and Availability, and the Digital Services Act trader status (App Information; needed when the app is
   offered in an EU country). A submission blocked with "unfulfilled compliance requirement" points at one of these.

## Push on iPhones

Android needs nothing in a store account. The iOS project leaves push out on purpose: with the entitlement in the project and no
push on the App ID, the release would stop at signing. Without `FCM_IOS_APP_ID` the app offers nothing on an iPhone, so **leave it empty
until a build with these steps is in the stores** (`infra/deploy/README.md`, "Notifications on devices").

1. Apple developer account → Identifiers → `com.malyaty.app` → switch on **Push Notifications** (neither certificate is needed).
2. Keys → a key with *Apple Push Notifications service*, for production too. Upload the `.p8` in the Firebase console: Project settings →
   Cloud Messaging → the iOS app, with the Key ID and the Team ID.
3. Profiles → delete the App Store profile of `com.malyaty.app`. It was made before step 1 and knows no push. The next run of
   the iOS release makes a new one.
4. Add `apps/mobile/ios/Runner/Runner.entitlements`:

   ```xml
   <?xml version="1.0" encoding="UTF-8"?>
   <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
   <plist version="1.0">
   <dict>
   	<key>aps-environment</key>
   	<string>production</string>
   </dict>
   </plist>
   ```

5. In `apps/mobile/ios/Runner.xcodeproj/project.pbxproj`, next to each of the three
   `PRODUCT_BUNDLE_IDENTIFIER = com.malyaty.app;` (Debug, Release, Profile): `CODE_SIGN_ENTITLEMENTS = Runner/Runner.entitlements;`.
   `production` is what TestFlight and the store need. For a debug build on your own phone, check the value in the signed app: it
   has to be `development` there.
6. No background mode: every push has a text, and the app does nothing with it in the background. `remote-notification` in
   `UIBackgroundModes` would only be needed for silent pushes.
7. Run the iOS release, install the build from TestFlight, set `FCM_IOS_APP_ID`, turn reminders on and use *Send a try*.
8. Publish the App Privacy answer about the Device ID (`apps/mobile/store/app-store/README.md`).

## Before the first submission

- Register `malyaty.online` and publish the privacy policy, support and marketing pages: both stores open the URLs in
  `apps/mobile/store/listing.json` and the `app-store/*.json` files.
- Review the listing texts: they are a first draft written from the scope, before product design and branding.
- **Claude.** Messages and photos go to Anthropic to answer them. That is optional and starts only after the user agrees in
  the app. The microphone is used by the phone's own speech recognition, and we keep no sound. The answers in both consoles,
  the privacy policy and the agreement in the app have to say the same: change them together. Google also wants a way to
  report an offensive AI answer inside the app: "Report" under each answer (`apps/mobile/store/google-play/README.md`).
- Add the screenshots to `apps/mobile/store/` once the screens exist (the icon and the feature graphics are there), then
  run **Store listing** with `dry_run` on to check sizes and limits, and again with it off.
