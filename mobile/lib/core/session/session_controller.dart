import 'dart:async';
import 'dart:convert';

import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../app/locale_controller.dart';
import '../api/api_failure.dart';
import '../reference/device_region.dart';
import '../storage/display_cache.dart';
import '../storage/storage_providers.dart';
import 'auth_api.dart';
import 'session_providers.dart';

enum SessionStatus {
  /// The app just started and is reading the token from secure storage.
  restoring,
  signedOut,
  signedIn,

  /// There is a token, but the user could not be fetched and nothing is cached: the API cannot be reached.
  unreachable,
}

class SessionState {
  const SessionState({required this.status, this.user, this.token, this.confirmEmailPrompt = false});

  final SessionStatus status;
  final User? user;

  /// The device token, in memory for the API client. On disk it lives only in secure storage.
  final String? token;

  /// True right after registering: the "confirm your email" screen is shown once.
  final bool confirmEmailPrompt;

  bool get isSignedIn => status == SessionStatus.signedIn;
}

/// Who is signed in on this phone. The device token is stored only in the platform's secure storage (Keychain /
/// Keystore) and removed on sign-out, on a `401`, and when the app lock gives up.
class SessionController extends Notifier<SessionState> {
  static const tokenKey = 'auth.token';
  static const userKey = 'auth.user';

  /// In plain storage while somebody is signed in. Android throws an entry of the secure storage away when it cannot
  /// decrypt it any more. With the mark there and the token gone, what else the session left is removed too.
  static const markKey = 'session.on';
  static const selectedWorkspaceKey = 'workspace.selected';

  AuthApi get _auth => ref.read(authApiProvider);

  @override
  SessionState build() {
    unawaited(_restore());
    return const SessionState(status: SessionStatus.restoring);
  }

  Future<void> _restore() async {
    final store = ref.read(secureStoreProvider);
    final prefs = ref.read(keyValueStoreProvider);
    String? token;
    String? cachedUser;
    var gone = false;
    try {
      token = await store.read(tokenKey);
      cachedUser = await store.read(userKey);
      gone = token == null && prefs.read(markKey) != null;
    } on Exception {
      token = null;
    }
    // Signed out in the meantime (the app lock could not be checked): what was read no longer counts.
    if (!ref.mounted || state.status != SessionStatus.restoring) return;
    if (token == null) {
      state = const SessionState(status: SessionStatus.signedOut);
      if (gone) await _clear();
      return;
    }
    if (prefs.read(markKey) == null) unawaited(prefs.write(markKey, '1'));
    final user = _decodeUser(cachedUser);
    if (user != null) {
      // Show the app at once with what was known, and check with the API behind it.
      state = SessionState(status: SessionStatus.signedIn, user: user, token: token);
      unawaited(refreshQuietly());
      return;
    }
    state = SessionState(status: SessionStatus.restoring, token: token);
    await retry();
  }

  /// The app is in front again. The user may have confirmed their email in the browser in the meantime.
  Future<void> refreshQuietly() async {
    try {
      await refreshUser();
    } on ApiFailure {
      // The app keeps showing the user it knew; a 401 has already ended the session.
    }
  }

  /// Fetches the user again when the app started with a token but could not reach the API.
  Future<void> retry() async {
    final token = state.token;
    if (token == null) return;
    state = SessionState(status: SessionStatus.restoring, token: token);
    try {
      await _storeUser(await _auth.me());
    } on UnauthenticatedFailure {
      // The API client already ended the session.
    } on ApiFailure {
      if (ref.mounted && state.token == token) {
        state = SessionState(status: SessionStatus.unreachable, token: token);
      }
    }
  }

  /// Signs in with `POST /auth/token`. Returns null when signed in, or the challenge to answer when two-factor
  /// authentication is on ([answerChallenge]).
  Future<String?> signIn({required String email, required String password}) async {
    final device = ref.read(deviceIdentityProvider);
    final result = await _auth.issueToken(
      email: email,
      password: password,
      deviceName: await device.deviceName(),
      platform: device.platform,
    );
    if (result.twoFactorRequired) return result.challenge ?? '';
    await _accept(result);
    return null;
  }

  /// Finishes a sign-in with a code from the authenticator app or with a recovery code.
  Future<void> answerChallenge(String challenge, {String? code, String? recoveryCode}) async {
    await _accept(await _auth.answerChallenge(challenge: challenge, code: code, recoveryCode: recoveryCode));
  }

  Future<void> register({required String name, required String email, required String password}) async {
    final device = ref.read(deviceIdentityProvider);
    final deviceName = await device.deviceName();
    // The API's own defaults are Egypt's. Where the phone says it is somewhere else, that is the better guess.
    final region = await ref.read(readDeviceRegionProvider)();
    final result = await withGuessedTimezone(
      region.timezone,
      (timezone) => _auth.register(
        name: name,
        email: email,
        password: password,
        locale: ref.read(languageCodeProvider),
        timezone: timezone,
        displayCurrency: region.currency,
        deviceName: deviceName,
        platform: device.platform,
      ),
    );
    await _accept(result, confirmEmailPrompt: !(result.user?.emailVerified ?? false));
  }

  /// `GET /me`: after the user confirmed their email, changed their profile on another device, and so on.
  Future<User?> refreshUser() async {
    if (!state.isSignedIn) return null;
    final user = await _auth.me();
    await _storeUser(user);
    return user;
  }

  Future<void> updateProfile({String? name, String? locale}) async {
    await _storeUser(await _auth.updateMe(name: name, locale: locale));
  }

  Future<void> changePassword({required String currentPassword, required String newPassword}) async {
    await _storeUser(await _auth.updateMe(password: newPassword, currentPassword: currentPassword));
  }

  /// Takes a user the API just returned (for example after switching two-factor authentication).
  Future<void> setTwoFactorEnabled(bool enabled) async {
    final user = state.user;
    if (user == null) return;
    final json = user.toJson()..['two_factor_enabled'] = enabled;
    await _storeUser(User.fromJson(json));
  }

  /// Whether [userId] is (still) the one signed in. Asked when an answer arrives, before it is kept.
  bool isUser(String userId) => state.isSignedIn && state.user?.id == userId;

  void dismissConfirmEmailPrompt() {
    if (!state.confirmEmailPrompt) return;
    state = SessionState(status: state.status, user: state.user, token: state.token);
  }

  /// Signs out. The app shows the sign-in screen at once and everything about the session is removed from the phone;
  /// `POST /auth/logout` revokes the device token beside that. A slow or missing connection never keeps somebody
  /// signed in: after too many wrong PINs the app must not stay open while a request runs.
  Future<void> signOut() async {
    final inMemory = state.token;
    state = const SessionState(status: SessionStatus.signedOut);
    final token = inMemory ?? await _storedToken();
    final revoked = token == null ? null : _revoke(token);
    await _clear();
    await revoked;
  }

  Future<void> _revoke(String token) async {
    try {
      await _auth.logout(token);
    } on ApiFailure {
      // Offline or already revoked: the token is removed from this phone either way.
    }
  }

  Future<String?> _storedToken() async {
    try {
      return await ref.read(secureStoreProvider).read(tokenKey);
    } on Exception {
      return null;
    }
  }

  /// The API answered `401` to [token]: the session is over. Nothing is sent; the phone is cleared.
  Future<void> expire(String token) async {
    if (state.token != token) return;
    await _clear();
  }

  Future<void> _accept(AuthResult result, {bool confirmEmailPrompt = false}) async {
    final token = result.token;
    final user = result.user;
    if (token == null || user == null) throw const ServerFailure();
    final store = ref.read(secureStoreProvider);
    // A new session starts without the lock of an earlier one, whatever ended that.
    await ref.read(appLockProvider.notifier).reset();
    try {
      await store.write(tokenKey, token);
      await store.write(userKey, jsonEncode(user.toJson()));
      await ref.read(keyValueStoreProvider).write(markKey, '1');
    } on Exception {
      // Without secure storage the token has nowhere to be kept: the sign-in failed.
      await _revoke(token);
      throw const ServerFailure(code: 'storage_unavailable');
    }
    if (!ref.mounted) return;
    // A phone that has no language chosen yet follows the account's language.
    final prefs = ref.read(keyValueStoreProvider);
    if (prefs.read(LocaleController.storageKey) == null && (user.locale == 'ar' || user.locale == 'en')) {
      ref.read(localeProvider.notifier).set(Locale(user.locale));
    }
    state = SessionState(
      status: SessionStatus.signedIn,
      user: user,
      token: token,
      confirmEmailPrompt: confirmEmailPrompt,
    );
  }

  Future<void> _storeUser(User user) async {
    final token = state.token;
    if (token == null) return;
    final store = ref.read(secureStoreProvider);
    try {
      await store.write(userKey, jsonEncode(user.toJson()));
      // Signed out while it was being written: nothing about the user may stay behind.
      if (ref.mounted && state.token != token) await store.delete(userKey);
    } on Exception {
      // Kept in memory; it is fetched again at the next start.
    }
    if (!ref.mounted || state.token != token) return;
    state = SessionState(
      status: SessionStatus.signedIn,
      user: user,
      token: token,
      confirmEmailPrompt: state.confirmEmailPrompt && !user.emailVerified,
    );
  }

  Future<void> _clear() async {
    // Signed out for the UI and the API client first; the storage follows.
    state = const SessionState(status: SessionStatus.signedOut);
    final secure = ref.read(secureStoreProvider);
    final prefs = ref.read(keyValueStoreProvider);
    final cache = ref.read(displayCacheProvider);
    final lock = ref.read(appLockProvider.notifier);
    // The token goes before the lock: if the app is closed half-way, there is never a token without its lock.
    try {
      await secure.delete(tokenKey);
      await secure.delete(userKey);
    } on Exception {
      try {
        await secure.deleteAll();
      } on Exception {
        // Nothing more can be done here; the token is no longer used by the app.
      }
    }
    await lock.reset();
    await prefs.remove(markKey);
    await prefs.remove(selectedWorkspaceKey);
    await cache.clear();
  }

  static User? _decodeUser(String? raw) {
    if (raw == null) return null;
    try {
      final decoded = jsonDecode(raw);
      return decoded is Map<String, dynamic> ? User.fromJson(decoded) : null;
    } on FormatException {
      return null;
    }
  }
}
