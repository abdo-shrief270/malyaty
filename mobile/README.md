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
| `lib/core/api/` | `ApiClient` and the typed failures (`ApiFailure`) every call throws |
| `lib/core/session/` | the session, workspaces and capabilities, with their providers (`session_providers.dart`) |
| `lib/core/lock/`, `lib/core/storage/` | the app lock, secure storage, plain storage, the display cache |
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
   );
   ```

2. Add its import and one line, `accountsFeature,`, at the end of `lib/app/feature_registry.dart`.

The shell shows a key only when `GET /me/capabilities` names it, and ignores keys nobody registered. `icons` adds an
icon name the shell does not know. The first feature to register a key keeps it.

Rules for a feature:

- Call the API through `apiClientProvider`. It adds the token, the workspace and the language. A `401` signs out, and a
  `403 module_disabled` fetches the capabilities again. Show errors with `failureMessage`.
- Watch `currentWorkspaceIdProvider` in every provider that loads workspace data, so a switch loads it again. Show
  the answer with `AsyncBody`: while a switch loads, Riverpod still offers the last workspace's value, and `AsyncBody`
  does not show it.
- Ask `canProvider('<module>.<action>')` before showing a control, never a role name or a module key.
- Show every amount with `MoneyText`. It is the one widget that hides amounts.
- Writes need a connection. They are never queued. `displayCacheProvider` keeps answers for display only.
- Use `EdgeInsetsDirectional` and `start`/`end`, so Arabic works by itself.

## What is stored on the phone

| Where | What |
|---|---|
| Keychain / Keystore | the device token, the signed-in user, the app lock (salted PIN hash, wrong tries) |
| Plain storage | language, hidden amounts, the chosen workspace, the last answers for display |

Signing out removes all of it except the language and the hidden-amounts choice, also without a connection.
The PIN is stored only as a PBKDF2-HMAC-SHA256 hash. A forgotten PIN is solved by signing out.

## Text and languages

The shell's strings are in `lib/app/l10n/strings_ar.dart` and `strings_en.dart`; a feature brings its own. Every key
exists in both, and `test/core/strings_test.dart` checks that and that every key used exists. Arabic is the fallback
language. The product name is never written in code: use the `app.name` key.

## Native settings

- Android: `MainActivity` is a `FlutterFragmentActivity` with AppCompat themes, which the biometric dialog needs.
  Backups are off (`allowBackup`, `data_extraction_rules.xml`), because the token cannot be read on another phone. From
  Android 13 the app switcher shows no picture of the app; on every phone, once the app lock is on,
  the app also covers itself when it leaves the front.
- iOS: `NSFaceIDUsageDescription` in `Info.plist` holds both languages.

## Tests

`test/core/` is plain Dart: API client, session, lock, money, capabilities, strings. `test/app/` drives whole screens
with `Harness` (`test/support/harness.dart`), which replaces the API, storage, biometrics and the clock.
`pump(tester, small: true)` uses a 320 x 640 phone with text enlarged by half, where an overflow fails the test. Pass
`features:` to test how a feature registers.

## Release builds

Store builds come from GitHub Actions ([`docs/store-release.md`](../docs/store-release.md)). The same script runs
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
