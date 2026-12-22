# Mobile

Flutter 3.50 app for Android and iOS (Riverpod, no code-generation packages). Package and bundle ID:
`com.malyaty.app`.

This is the scaffold (WP-000): a placeholder home screen in Arabic and English. The mobile shell (WP-006) adds
sign-in, secure token storage and the app lock. Each module then lives in `lib/features/<module>/` (`data/`,
`domain/`, `presentation/`).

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
`APP_VERSION` and `ERROR_TRACKING_DSN`.

## Text and languages

Strings live in `lib/app/app_strings.dart` in Arabic and English; every key must exist in both. Arabic is the
fallback language. The product name is never written in code: use the `app.name` key.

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
