# Mobile

Flutter 3.50 app for Android and iOS (Riverpod, no code-generation packages). Package and bundle ID:
`com.malyaty.app`.

The shell (WP-006) holds sign-in, the app lock, the home screen and the settings. Each module lives in
`lib/features/<module>/` (`data/`, `domain/`, `presentation/`) and registers itself.

## Run it

```bash
flutter pub get
flutter run                                   # Android: the staging flavor, API on the emulator's 10.0.2.2:8000
flutter run --dart-define=API_BASE_URL=http://192.168.1.10:8000    # a phone on the same network
```

## Commands

| Command | What it does |
|---|---|
| `dart format lib test` | format (CI fails on unformatted code) |
| `flutter analyze` | static analysis |
| `flutter test test` | widget and unit tests |

## Flavors and settings

Android has two flavors: `staging` (`com.malyaty.app.staging`, installs beside the store app) and `prod`
(`com.malyaty.app`). iOS has one app; its API is chosen at build time.

Build-time settings are `--dart-define` values read in `lib/app/app_config.dart`: `API_BASE_URL`, `APP_ENV`,
`APP_VERSION`, `ERROR_TRACKING_DSN`, `LOCK_AFTER_SECONDS` (time in the background before the app locks, 60 until the
user picks another) and `LOCK_MAX_ATTEMPTS` (wrong PINs before the user is signed out, 5).

## Where things are

| Folder | Holds |
|---|---|
| `lib/app/` | the app, the shell, sign-in, the lock screens, settings, the feature registry |
| `lib/app/l10n/` | the shell's strings, Arabic and English |
| `lib/core/api/` | `ApiClient` (JSON, uploads, downloads), `IdempotencyKey`, and the typed failures (`ApiFailure`) every call throws |
| `lib/core/session/` | the session, workspaces and capabilities, with their providers (`session_providers.dart`) |
| `lib/core/lock/`, `lib/core/storage/` | the app lock, secure storage, plain storage, the display cache |
| `lib/core/device/` | what only native code knows: the clock since the phone started, the timezone |
| `lib/core/push/` | push on this phone, behind an interface: Firebase, its address for the phone, taps |
| `lib/core/reference/` | countries, currencies and timezones, all of them ones the API accepts |
| `lib/core/money/` | `Money` (integer minor units) and its formatter |
| `lib/core/widgets/`, `lib/core/theme/` | the shared widgets (import `widgets.dart`) and the design tokens |

## Add a feature

1. Describe it in `lib/features/<module>/<module>_feature.dart`:

   ```dart
   final accountsFeature = Feature(
     key: 'accounts',
     screens: {'accounts': (_) => const AccountsScreen()},          // `nav` keys
     homeWidgets: {'balances': (_, entry) => const BalancesCard()}, // `widgets` keys
     quickActions: {
       'account.create': QuickAction(
         icon: LucideIcons.plus,
         labelKey: 'accounts.add',
         onSelected: (context, ref) => openAccountForm(context),
       ),
     },
     strings: const {'ar': accountsAr, 'en': accountsEn},           // with `nav.accounts` for the label
     settingsSections: [                                            // a row on "More"
       SettingsSection(
         key: 'accounts-import',
         group: SettingsGroup.workspace,                            // or `account`: the user and this phone
         icon: LucideIcons.fileUp,
         labelKey: 'accounts.import',
         permission: 'accounts.create',
         order: 70,                                                 // the shell's own rows use 10, 20, 30...
         builder: (_) => const ImportScreen(),
       ),
     ],
     headerActions: [                                               // a button on the home screen, before the eye
       HeaderAction(
         key: 'notifications',
         icon: LucideIcons.bell,
         labelKey: 'notifications.title',
         count: (ref) => ref.watch(unreadCountProvider).value,      // a number on it; null or 0 shows none
         onSelected: (context, ref) => openNotifications(context),
       ),
     ],
     firstStep: (_) => const FirstBalancesScreen(),                 // rarely: what a new workspace fills in first
     welcome: (_) => const WelcomeScreen(),                         // rarely: the first page without a workspace
     onStart: (ref) => ref.read(oldReportsProvider),                // rarely: what an earlier run left on the phone
     onReturn: (ref) => ref.invalidate(notificationsProvider),      // rarely: what changed while the app was away
   );
   ```

2. Add its import and one line, `accountsFeature,`, at the end of `lib/app/feature_registry.dart`.

A home widget needs the string `home.widget.<key>` in both languages: its name on the page where the home is arranged.

The shell shows a key only when `GET /me/capabilities` names it, and ignores keys nobody registered. `icons` adds an
icon name the shell does not know. The first feature to register a key keeps it.

`firstStep` is the screen that opens over the home page of a workspace somebody just created (the first accounts). The
first feature that has one wins. It has to close itself when there is nothing to do, and can always be left for later.

`welcome` is the page of somebody who has no workspace yet (`onboarding`), instead of the shell's form for one. It makes the
first workspace with its accounts, so no `firstStep` follows it. The form stays for every further workspace.

`onStart` runs once, right after the app's first frame, also when nobody is signed in and before the capabilities are
there. It is for cleaning up what an earlier run may have left on the phone, and for handing another feature what it shows on
its own screens (`transactions` gives accounts and contacts their links, so that neither imports it). It calls no API and
shows nothing. `attachments` deletes with it the files it gave to other apps. `notifications` starts what waits for no screen: push
on this phone, and opening what a tapped push is about once somebody is signed in and the app lock is open. What a notification
about a budget opens is the screen that some feature registers for the nav key `budgets` (`presentation/targets.dart`); without one a
tap in the list only marks it as read, and a tap on a push opens the list.

`onReturn` runs when somebody signed in comes back to the app, at most once in five minutes and never while something
typed is not saved. It loads again what may have changed elsewhere. The capabilities load again without it, and so does
what follows `transactionChangesProvider`, such as most lists of the home page.

Settings rows and header actions are not named by the capabilities: they show to every member who holds their
`permission`, or to everybody without one. The API leaves a permission in the capabilities when its module is off;
`Capabilities.can` and `canProvider` say no then, as on the web. A module can be switched off by somebody else at any
moment, so every screen must still handle `403 module_disabled`.

Rules for a feature:

- Call the API through `apiClientProvider`. It adds the token, the workspace and the language. A `401` signs out, and a
  `403 module_disabled` fetches the capabilities again. Show errors with `failureMessage`.
- Watch `currentWorkspaceIdProvider` in every provider that loads workspace data, so a switch loads it again. Show
  the answer with `AsyncBody`: while a switch loads, Riverpod still offers the last workspace's value, and `AsyncBody`
  does not show it.
- Ask `canProvider('<module>.<action>')` before showing a control, never a role name or a module key.
- Show every amount with `MoneyText`. It is the one widget that hides amounts.
- Writes need a connection. They are never queued. `displayCacheProvider` keeps answers for display only.
- A form closes itself with `closePage(context, result)` once its save has answered. `Navigator.pop` closes what is on
  top by then, such as an open sheet, and the form would stay to be sent again. Put the form in a `LeaveGuard`: it asks
  before something typed is lost, and says while a save is under way that it cannot be taken back. Whoever leaves then
  still has to hear how it went: make a `LateMessages` before the request and use it for the result.
- A refusal (`403`) is the last word until the API answers again. A loader that shows its last answer without a
  connection must not bring back what was refused after it, and deletes its copy on the phone.
- Use `EdgeInsetsDirectional` and `start`/`end`, so Arabic works by itself.
- A card of Claude can change any record. A feature that keeps answers in a provider adds a line to `recordsChangedProvider`
  (`features/assistant`), so that they load again after one was approved.

## Money, uploads and downloads

- **Every POST that moves money sends an `Idempotency-Key`**, so "Try again" after a lost connection cannot record it
  twice. Keep one `IdempotencyKey` in the state of the form and pass it with every attempt:

  ```dart
  final _once = IdempotencyKey();
  // in the submit handler:
  await api.post('/transactions', body: body, idempotency: _once);
  ```

  The key stays the same for the same route and body. A corrected body gets a new one, and so does whatever is sent
  after a success. The API also keeps the answer to a request that failed on its side (`5xx`) for a day and repeats it
  for the same key, because nobody knows how far it got: after a `ServerFailure`, send the user to the list to look
  before they start a new form. `409 idempotency_in_progress` means the first attempt is still running.
- **Files go up** with `api.upload('/attachments', files: [UploadFile.path(path, name: name)], fields: {...})`
  (`multipart/form-data`). A file that cannot be read is a `FileFailure`. With an idempotency key, call `renew()` when
  the user picks another file: the key follows the name and size, not the content.
- **Files come down** with `api.download('/invoices/1/pdf')`, which returns the bytes, the type and a safe file name.
  They are held in memory.

Both may take 2 minutes (`transferTimeout`); every other call has 20 seconds. All failures are `ApiFailure`s.

## The app lock

- It measures the time in the background with two clocks: the one on the wall, and the time since the phone started,
  which nobody can set (`BootClock`, over the method channel `app/device`). It locks when either says the time is up,
  when either went backwards, and when the second one cannot be read.
- Biometrics are never switched on without asking. Switching them on, a longer time, another PIN and turning the lock
  off all need the present PIN.
- Android can throw away an entry of the secure storage it cannot decrypt any more. Marks in plain storage (`lock.on`,
  `session.on`) tell that from "there never was one": the app then signs out instead of opening without its lock.

## What is stored on the phone

| Where | What |
|---|---|
| Keychain / Keystore | the device token, the signed-in user, the app lock (salted PIN hash, wrong tries) |
| Plain storage | language, hidden amounts, the chosen workspace, the last answers for display, the two marks, and for push (`push.phone`): whether reminders are on here, whether Firebase may still have an address, Firebase's public options, and a fingerprint of the address the API was told in this session, with its language |
| Firebase (only once reminders were turned on) | its installation id and the address of the phone. On Android also the last pushes, which never have an amount |

Signing out removes all of it except the language, the hidden-amounts choice and `push.phone`, also without a connection.
The address of the phone and the pushes it still shows are deleted in the same moment. Firebase needs a connection for that:
without one it is tried again each time the app starts or comes back to the front, until it worked. The API forgets the address
with the session in any case.
The API is told the address once for each session, address and language, not at every start: a phone that was removed in the list of
another device stays off, and offers to turn it on again.
The PIN is stored only as a PBKDF2-HMAC-SHA256 hash. A forgotten PIN is solved by signing out.

## Text and languages

The shell's strings are in `lib/app/l10n/strings_ar.dart` and `strings_en.dart`, the names of countries and
currencies in `places_ar.dart` and `places_en.dart`; a feature brings its own. Every key
exists in both, and `test/core/strings_test.dart` checks that and that every key used exists. Arabic is the fallback
language. The product name is never written in code: use the `app.name` key.

One word for one thing in Arabic: a workspace is مساحة العمل, a plan is باقة, two-factor authentication is
التحقق بخطوتين.

A field for a code of digits takes `CodeDigitsFormatter`, so pasted spaces and Arabic or Persian digits work.

## Native settings

- Android: `MainActivity` is a `FlutterFragmentActivity` with AppCompat themes, which the biometric dialog needs.
  Backups are off (`allowBackup`, `data_extraction_rules.xml`), because the token cannot be read on another phone. From
  Android 13 the app switcher shows no picture of the app; on every phone, once the app lock is on,
  the app also covers itself when it leaves the front.
- Android permissions: `open_filex` brings `READ_EXTERNAL_STORAGE`, `READ_MEDIA_IMAGES`, `READ_MEDIA_VIDEO` and
  `READ_MEDIA_AUDIO`, and the manifest removes them (`tools:node="remove"`): the app opens only its own files and picks
  photos with the system's picker. After an update of a package that handles files, look at the merged manifest again.
- Speaking to Claude (`features/ai`) uses the phone's own speech recognition: `RECORD_AUDIO` with the `<queries>` for the
  recognition service, and no Bluetooth permission, so a headset's microphone is not used. The sound goes to the phone's
  recognition alone, which may send it to its maker; the app gets words.
- Android `FileProvider`: the manifest limits the one of `open_filex` (`com.crazecoder.openfile.FileProvider`) to the
  folder `attachments/opened/` in the cache, with `res/xml/opened_files.xml`. Another app can read only what was opened
  in it.
- iOS texts in `Info.plist`, each with both languages in one string: `NSFaceIDUsageDescription` for the app lock,
  `NSCameraUsageDescription` for photos of receipts and documents, and `NSPhotoLibraryUsageDescription`, which the App
  Store asks for because of `image_picker`, although the system's photo picker needs no permission. `NSMicrophoneUsageDescription`
  and `NSSpeechRecognitionUsageDescription` are for speaking to Claude.
- Both: `MainActivity.kt` and `AppDelegate.swift` answer the method channel `app/device`, `bootMillis` (time since the
  phone started, sleep included) and `timezone` (its name). The Dart side is `lib/core/device/device_channel.dart`. For push they
  also answer `openNotificationSettings`, `nameNotificationChannel` (Android only) and `clearNotifications`, called from
  `lib/core/push/firebase_push_service.dart`.
- Push: there is no `google-services.json`, no `GoogleService-Info.plist` and no Google plugin in Gradle. The options come from
  `GET /push-config`, and Firebase starts from Dart once the user wants reminders on this phone. The manifest removes
  `FirebaseInitProvider`, and both manifests switch off the automatic address, Analytics and delivery statistics. After an
  update of `firebase_core` or `firebase_messaging`, look at the merged manifest again.
- Android's look of a push: the channel `reminders` (`res/values/notifications.xml`; its name is given by Dart in the language
  of the app), `drawable/ic_notification.xml` and the colour `notification`. The channel keeps its id, or the user's choices
  about it are lost. `POST_NOTIFICATIONS` is asked for only after a tap on "Turn on".
- An iPhone gets no push yet: the entitlement is not in the project, because the release would not be signed without steps in the
  Apple account. What to add is in `docs/store-release.md`, "Push on iPhones". Until then the API must have no iOS app id, and
  the app offers nothing there.

## Known gaps

- **Links do not open the app yet.** App Links and Universal Links need the final domain (`assetlinks.json`,
  `apple-app-site-association`, the intent filter and the entitlement), and the product name may still change. The
  Dart side is ready: `/invites/<token>` opens the invitation, every other address only brings the app to the front.
  Until then an invitation is pasted ("More", then "Join with an invitation").
- **A fingerprint or face added later opens the app too**, when biometric unlock is on. `local_auth` does not say that
  the enrolment changed. The app says so before biometrics are switched on, and adding one needs the phone's own code.

## Tests

`test/core/` is plain Dart: API client, session, lock, money, capabilities, strings. `test/app/` drives whole screens
with `Harness` (`test/support/harness.dart`), which replaces the API, storage, biometrics, the
timezone and both clocks (`h.now` moves them together, `h.bootClock.drift` one alone).
`pump(tester, small: true)` uses a 320 x 640 phone with text enlarged by half, where an overflow fails the test. Pass
`features:` to test how a feature registers.

## Release builds

Store builds come from GitHub Actions ([`docs/store-release.md`](../../docs/store-release.md)). The same script runs
locally:

```bash
API_BASE_URL=https://api.example.com tool/build_release.sh prod appbundle    # or: staging apk, prod ipa
```

It refuses a non-HTTPS API address, sets the version the app reports, and obfuscates the Dart code (symbols go to
`build/symbols/`). Android signing reads `android/key.properties` (`storeFile`, `storePassword`, `keyAlias`,
`keyPassword`) or the `ANDROID_KEYSTORE_PATH`, `ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_ALIAS` and
`ANDROID_KEY_PASSWORD` variables; without either, the build is signed with the debug key and the stores reject it.
Never commit a keystore or `key.properties`.

## Store listing

`store/` holds the listing both stores show, in Arabic and English: see
[`store/google-play/README.md`](store/google-play/README.md) and
[`store/app-store/README.md`](store/app-store/README.md).
