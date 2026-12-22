import 'dart:convert';

import '../storage/secure_store.dart';
import 'biometric_authenticator.dart';
import 'pin_hasher.dart';

/// What the lock remembers, kept as one value in the platform's secure storage.
class LockSettings {
  const LockSettings({
    this.pin,
    this.biometric = false,
    this.timeoutSeconds = AppLock.defaultTimeoutSeconds,
    this.failedAttempts = 0,
  });

  factory LockSettings.fromJson(Map<String, dynamic> json, {required int defaultTimeoutSeconds}) => LockSettings(
    pin: json['pin'] is Map<String, dynamic> ? PinHash.fromJson(json['pin'] as Map<String, dynamic>) : null,
    biometric: json['biometric'] == true,
    timeoutSeconds: json['timeout_seconds'] is int ? json['timeout_seconds'] as int : defaultTimeoutSeconds,
    failedAttempts: json['failed_attempts'] is int ? json['failed_attempts'] as int : 0,
  );

  /// Null while the lock is off.
  final PinHash? pin;
  final bool biometric;
  final int timeoutSeconds;

  /// Wrong PINs in a row. Stored, so closing the app does not give new tries.
  final int failedAttempts;

  bool get enabled => pin != null;

  LockSettings copyWith({PinHash? pin, bool? biometric, int? timeoutSeconds, int? failedAttempts}) => LockSettings(
    pin: pin ?? this.pin,
    biometric: biometric ?? this.biometric,
    timeoutSeconds: timeoutSeconds ?? this.timeoutSeconds,
    failedAttempts: failedAttempts ?? this.failedAttempts,
  );

  Map<String, dynamic> toJson() => {
    'pin': pin?.toJson(),
    'biometric': biometric,
    'timeout_seconds': timeoutSeconds,
    'failed_attempts': failedAttempts,
  };
}

/// What the UI needs to know about the lock.
class LockSnapshot {
  const LockSnapshot({
    this.ready = false,
    this.enabled = false,
    this.locked = false,
    this.biometricEnabled = false,
    this.biometricAvailable = false,
    this.timeoutSeconds = AppLock.defaultTimeoutSeconds,
    this.remainingAttempts = AppLock.defaultMaxAttempts,
  });

  /// False until the settings were read from secure storage. The app shows nothing behind the lock until then.
  final bool ready;
  final bool enabled;
  final bool locked;
  final bool biometricEnabled;

  /// The phone can recognise a fingerprint or a face right now.
  final bool biometricAvailable;
  final int timeoutSeconds;

  /// Wrong PINs left before the user is signed out.
  final int remainingAttempts;

  /// Biometrics are offered on the lock screen.
  bool get canUseBiometrics => enabled && biometricEnabled && biometricAvailable;
}

enum PinCheck {
  correct,
  wrong,

  /// The limit of wrong PINs was reached: the app stays locked and the user must be signed out.
  tooManyAttempts,
}

/// The app lock, in plain Dart: no widgets, no plugins, a clock that can be set. It asks for biometrics with the
/// PIN as the fallback (and as the only way where there is no biometric hardware), locks on cold start and after
/// the app was in the background for at least the timeout, and gives up after a limited number of wrong PINs.
class AppLock {
  AppLock({
    required this._store,
    required this._biometrics,
    PinHasher? hasher,
    DateTime Function()? now,
    this.maxAttempts = defaultMaxAttempts,
    this.initialTimeoutSeconds = defaultTimeoutSeconds,
  }) : _hasher = hasher ?? PinHasher(),
       _now = now ?? DateTime.now;

  static const storageKey = 'lock.settings';
  static const pinLength = 4;
  static const defaultMaxAttempts = 5;
  static const defaultTimeoutSeconds = 60;

  /// The background times the user can choose from, in seconds. 0 locks every time the app is left.
  static const timeoutChoices = [0, 60, 300];

  final SecureStore _store;
  final BiometricAuthenticator _biometrics;
  final PinHasher _hasher;
  final DateTime Function() _now;
  final int maxAttempts;
  final int initialTimeoutSeconds;

  late LockSettings _settings = LockSettings(timeoutSeconds: initialTimeoutSeconds);
  bool _ready = false;
  bool _locked = false;
  bool _biometricAvailable = false;
  bool _authenticating = false;
  DateTime? _backgroundedAt;

  LockSnapshot get snapshot => LockSnapshot(
    ready: _ready,
    enabled: _settings.enabled,
    locked: _locked,
    biometricEnabled: _settings.biometric,
    biometricAvailable: _biometricAvailable,
    timeoutSeconds: _settings.timeoutSeconds,
    remainingAttempts: (maxAttempts - _settings.failedAttempts).clamp(0, maxAttempts),
  );

  /// No tries are left. Only signing out ([reset]) leads on from here, also after the app was closed and opened.
  bool get _exhausted => _settings.enabled && _settings.failedAttempts >= maxAttempts;

  static bool isValidPin(String pin) => RegExp('^[0-9]{$pinLength}\$').hasMatch(pin);

  /// Cold start: reads the settings and, when the lock is on, starts locked.
  ///
  /// Returns false when the caller must end the session instead of opening the app: the stored settings exist but
  /// cannot be read, or the tries were used up and the app was closed before the sign-out was finished.
  Future<bool> load() async {
    final stored = await _read();
    _settings = stored ?? LockSettings(timeoutSeconds: initialTimeoutSeconds);
    _biometricAvailable = await _biometrics.isAvailable();
    _locked = _settings.enabled;
    _backgroundedAt = null;
    _ready = true;
    return stored != null && !_exhausted;
  }

  /// Turns the lock on with [pin]. The app stays open: the person just proved they are here.
  Future<void> enable(String pin, {bool biometric = false}) async {
    if (!isValidPin(pin)) throw ArgumentError('The PIN must be $pinLength digits.');
    _biometricAvailable = await _biometrics.isAvailable();
    _settings = LockSettings(
      pin: _hasher.hash(pin),
      biometric: biometric && _biometricAvailable,
      timeoutSeconds: _settings.timeoutSeconds,
    );
    _locked = false;
    await _write();
  }

  /// Turns the lock off. Needs the PIN; a wrong one counts as an attempt.
  Future<PinCheck> disable(String pin) async {
    final check = await _check(pin);
    if (check == PinCheck.correct) {
      _settings = LockSettings(timeoutSeconds: _settings.timeoutSeconds);
      _locked = false;
      await _write();
    }
    return check;
  }

  Future<PinCheck> changePin(String currentPin, String newPin) async {
    if (!isValidPin(newPin)) throw ArgumentError('The PIN must be $pinLength digits.');
    final check = await _check(currentPin);
    if (check == PinCheck.correct) {
      _settings = _settings.copyWith(pin: _hasher.hash(newPin));
      await _write();
    }
    return check;
  }

  /// Returns whether biometrics are on afterwards: turning them on needs hardware with something enrolled.
  Future<bool> setBiometric(bool on) async {
    if (!_settings.enabled) return false;
    _biometricAvailable = await _biometrics.isAvailable();
    _settings = _settings.copyWith(biometric: on && _biometricAvailable);
    await _write();
    return _settings.biometric;
  }

  Future<void> setTimeoutSeconds(int seconds) async {
    _settings = _settings.copyWith(timeoutSeconds: seconds < 0 ? 0 : seconds);
    await _write();
  }

  /// The app left the foreground.
  void appBackgrounded() {
    // The system's biometric dialog can itself push the app out of the foreground for a moment.
    if (_authenticating || !_settings.enabled) return;
    _backgroundedAt ??= _now();
  }

  /// The app is in front again: locks when it was away for at least the timeout.
  void appResumed() {
    final since = _backgroundedAt;
    _backgroundedAt = null;
    if (_authenticating || since == null || !_settings.enabled || _locked) return;
    final away = _now().difference(since);
    // A clock that went backwards says nothing about how long it was: lock.
    if (away.isNegative || away.inSeconds >= _settings.timeoutSeconds) _locked = true;
  }

  Future<PinCheck> unlockWithPin(String pin) async {
    final check = await _check(pin);
    if (check == PinCheck.correct) _locked = false;
    return check;
  }

  /// Asks the system for a fingerprint or a face. False leaves the app locked; the PIN still works.
  Future<bool> unlockWithBiometrics(BiometricPrompt prompt) async {
    if (!_settings.enabled || !_settings.biometric || _authenticating || _exhausted) return false;
    _authenticating = true;
    try {
      final recognised = await _biometrics.authenticate(prompt);
      if (recognised && _settings.enabled) {
        _locked = false;
        if (_settings.failedAttempts != 0) await _count(0);
      }
      return recognised && !_locked;
    } finally {
      _authenticating = false;
      _backgroundedAt = null;
    }
  }

  /// Forgets the PIN and every setting. Called on sign-out, so the next person starts without a lock.
  Future<void> reset() async {
    _settings = LockSettings(timeoutSeconds: initialTimeoutSeconds);
    _locked = false;
    _backgroundedAt = null;
    try {
      await _store.delete(storageKey);
    } on Exception {
      // The session is already gone; the next sign-in resets the lock again.
    }
  }

  Future<PinCheck> _check(String pin) async {
    final stored = _settings.pin;
    if (stored == null) return PinCheck.wrong;
    if (_exhausted) return PinCheck.tooManyAttempts;
    // The try is counted before it is checked, so closing the app in between does not give it back.
    await _count(_settings.failedAttempts + 1);
    if (_hasher.verify(pin, stored)) {
      await _count(0);
      return PinCheck.correct;
    }
    return _exhausted ? PinCheck.tooManyAttempts : PinCheck.wrong;
  }

  Future<void> _count(int failedAttempts) async {
    _settings = _settings.copyWith(failedAttempts: failedAttempts);
    try {
      await _write();
    } on Exception {
      // Still counted for as long as the app runs.
    }
  }

  /// The stored settings, the defaults when nothing is stored, or null when what is stored cannot be read.
  Future<LockSettings?> _read() async {
    try {
      final raw = await _store.read(storageKey);
      if (raw == null) return LockSettings(timeoutSeconds: initialTimeoutSeconds);
      final decoded = jsonDecode(raw);
      if (decoded is Map<String, dynamic>) {
        return LockSettings.fromJson(decoded, defaultTimeoutSeconds: initialTimeoutSeconds);
      }
      return null;
    } on Exception {
      return null;
    }
  }

  Future<void> _write() => _store.write(storageKey, jsonEncode(_settings.toJson()));
}
