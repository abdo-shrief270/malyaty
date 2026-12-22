/// Build-time settings, passed with `--dart-define`. `tool/build_release.sh` sets the first four for store builds, so
/// a release can never ship with the defaults below.
abstract final class AppConfig {
  /// The Laravel host without `/api/v1`. The default is the Android emulator's alias for the development machine.
  static const apiBaseUrl = String.fromEnvironment('API_BASE_URL', defaultValue: 'http://10.0.2.2:8000');

  /// `local`, `staging` or `production`.
  static const environment = String.fromEnvironment('APP_ENV', defaultValue: 'local');

  /// `1.2.0 (14)`: the version name and build number, sent to the API as `X-App-Version`.
  static const version = String.fromEnvironment('APP_VERSION', defaultValue: '1.0.0 (1)');

  /// Crash reporting; empty turns it off.
  static const errorTrackingDsn = String.fromEnvironment('ERROR_TRACKING_DSN');

  /// App lock: how long the app may stay in the background before it asks for the PIN again, until the user picks
  /// another time in the lock settings.
  static const lockAfterSeconds = int.fromEnvironment('LOCK_AFTER_SECONDS', defaultValue: 60);

  /// App lock: wrong PINs in a row before the user is signed out.
  static const lockMaxAttempts = int.fromEnvironment('LOCK_MAX_ATTEMPTS', defaultValue: 5);
}
