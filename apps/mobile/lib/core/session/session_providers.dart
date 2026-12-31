import 'dart:async';

import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

import '../../app/app_config.dart';
import '../../app/locale_controller.dart';
import '../api/api_client.dart';
import '../api/api_failure.dart';
import '../device/device_channel.dart';
import '../lock/app_lock.dart';
import '../lock/biometric_authenticator.dart';
import '../lock/pin_hasher.dart';
import '../reference/device_region.dart';
import '../storage/display_cache.dart';
import '../storage/storage_providers.dart';
import 'auth_api.dart';
import 'capabilities.dart';
import 'device_identity.dart';
import 'session_controller.dart';
import 'user.dart';
import 'workspace.dart';
import 'workspace_api.dart';

export 'capabilities.dart';
export 'session_controller.dart';
export 'user.dart';
export 'workspace.dart';

/// Riverpod 3 retries a failed provider by itself. The app does not: a failed read shows its error state with
/// "Try again", and a write is never repeated behind the user's back. Pass this to every `ProviderScope`.
Duration? noRetry(int retryCount, Object error) => null;

// ---------------------------------------------------------------------------------------------------------------
// The API

final httpClientProvider = Provider<http.Client>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return client;
});

/// The API client every feature uses: `ref.read(apiClientProvider).get('/accounts')`.
final apiClientProvider = Provider<ApiClient>((ref) {
  return ApiClient(
    httpClient: ref.watch(httpClientProvider),
    baseUrl: AppConfig.apiBaseUrl,
    appVersion: AppConfig.version,
    readToken: () => ref.read(sessionProvider).token,
    readLanguage: () => ref.read(languageCodeProvider),
    readWorkspaceId: () => ref.read(currentWorkspaceIdProvider),
    // 401: the token no longer works, so the user is signed out on this phone.
    onUnauthenticated: (token) => unawaited(ref.read(sessionProvider.notifier).expire(token)),
    // 403 module_disabled: the UI was built from capabilities that are no longer true.
    onModuleDisabled: () => ref.invalidate(capabilitiesLoaderProvider),
  );
});

final authApiProvider = Provider<AuthApi>((ref) => AuthApi(ref.watch(apiClientProvider)));

final workspaceApiProvider = Provider<WorkspaceApi>((ref) => WorkspaceApi(ref.watch(apiClientProvider)));

final deviceIdentityProvider = Provider<DeviceIdentity>((ref) => const PlatformDeviceIdentity());

final deviceTimezoneProvider = Provider<DeviceTimezone>((ref) => const PlatformDeviceTimezone());

/// Asks where the phone is. A function, not a value: people travel, so it is read every time.
final readDeviceRegionProvider = Provider<Future<DeviceRegion> Function()>((ref) {
  final timezone = ref.watch(deviceTimezoneProvider);
  return () async => DeviceRegion.of(
    timezoneName: await timezone.read(),
    localeCountry: WidgetsBinding.instance.platformDispatcher.locales.firstOrNull?.countryCode,
  );
});

// ---------------------------------------------------------------------------------------------------------------
// The session

final sessionProvider = NotifierProvider<SessionController, SessionState>(SessionController.new);

/// The signed-in user, or null.
final currentUserProvider = Provider<User?>((ref) => ref.watch(sessionProvider.select((s) => s.user)));

// ---------------------------------------------------------------------------------------------------------------
// Answers that belong to somebody

/// An answer with whose it is: a user, or a user in one workspace. Riverpod keeps showing the last value of a
/// provider while the next one loads; for these that would be another person's or another workspace's data.
typedef Owned<T> = ({String owner, T value});

/// What [loaded] says about [owner]. Until its own answer is there it is loading (or has failed): somebody else's
/// value is never passed on. A failed refresh keeps the last value of the same owner.
AsyncValue<T> _onlyOf<T>(AsyncValue<Owned<T>> loaded, String owner) {
  final last = loaded.value;
  if (last != null && last.owner == owner) return AsyncData(last.value);
  if (loaded.hasError && !loaded.isLoading) return AsyncError(loaded.error!, loaded.stackTrace!);
  return const AsyncLoading();
}

/// The id of the signed-in user, or an empty string.
final _userIdProvider = Provider<String>(
  (ref) => ref.watch(sessionProvider.select((s) => s.isSignedIn ? s.user?.id ?? '' : '')),
);

// ---------------------------------------------------------------------------------------------------------------
// Workspaces

/// The workspace the user picked on this phone, remembered between starts. It is a wish: [currentWorkspaceIdProvider]
/// is what is really used.
class SelectedWorkspaceId extends Notifier<String?> {
  @override
  String? build() {
    final userId = ref.watch(sessionProvider.select((s) => s.user?.id));
    if (userId == null) return null;
    return ref.watch(keyValueStoreProvider).read(SessionController.selectedWorkspaceKey);
  }

  void set(String id) {
    state = id;
    ref.read(keyValueStoreProvider).write(SessionController.selectedWorkspaceKey, id);
  }
}

final selectedWorkspaceIdProvider = NotifierProvider<SelectedWorkspaceId, String?>(SelectedWorkspaceId.new);

/// `GET /me/workspaces`. The last answer is kept for display when the API cannot be reached.
class WorkspacesController extends AsyncNotifier<Owned<List<Workspace>>> {
  static const cacheName = 'workspaces';

  @override
  Future<Owned<List<Workspace>>> build() async {
    final userId = ref.watch(_userIdProvider);
    if (userId.isEmpty) return (owner: userId, value: const <Workspace>[]);
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    try {
      final json = await ref.read(workspaceApiProvider).listRaw();
      if (session.isUser(userId)) unawaited(cache.write(cacheName, json));
      return (owner: userId, value: WorkspaceApi.parseList(json));
    } on ApiFailure catch (failure) {
      final cached = failure is UnauthenticatedFailure ? null : cache.read(cacheName);
      if (cached == null) rethrow;
      return (owner: userId, value: WorkspaceApi.parseList(cached));
    }
  }

  Future<void> refresh() async {
    ref.invalidateSelf();
    await future;
  }

  /// The list as it is shown now, and the same list after a write that changed it.
  List<Workspace> get _shown => _onlyOf(state, ref.read(_userIdProvider)).value ?? const [];

  void _show(List<Workspace> workspaces) => state = AsyncData((owner: ref.read(_userIdProvider), value: workspaces));

  /// `POST /workspaces`, then switches to the new workspace. With [timezoneIsGuess] the timezone came from the phone
  /// and not from the user: when the API does not know it, the workspace is created without it.
  Future<Workspace> create({
    required String type,
    required String persona,
    required String name,
    String? baseCurrency,
    String? country,
    String? timezone,
    bool timezoneIsGuess = false,
  }) async {
    Future<Workspace> send(String? timezone) => ref
        .read(workspaceApiProvider)
        .create(
          type: type,
          persona: persona,
          name: name,
          baseCurrency: baseCurrency,
          country: country,
          timezone: timezone,
        );
    final workspace = timezoneIsGuess ? await withGuessedTimezone(timezone, send) : await send(timezone);
    add(workspace);
    return workspace;
  }

  /// `PATCH /workspaces/{id}`. The id comes from the caller: this controller cannot read the current workspace,
  /// which is worked out from its own list. After another [persona] the caller loads the capabilities again: what the
  /// home page puts first follows it.
  Future<Workspace> save(
    String id, {
    required String name,
    required String country,
    required String timezone,
    required String locale,
    String? persona,
  }) async {
    final workspace = await ref
        .read(workspaceApiProvider)
        .update(id, name: name, country: country, timezone: timezone, locale: locale, persona: persona);
    if (ref.mounted) _show([for (final w in _shown) w.id == id ? workspace : w]);
    return workspace;
  }

  /// `DELETE /workspaces/{id}`. If it was the current one, the next one in the list becomes current.
  Future<void> delete(String id) async {
    await ref.read(workspaceApiProvider).delete(id);
    if (!ref.mounted) return;
    _show([..._shown.where((w) => w.id != id)]);
    ref.invalidateSelf();
  }

  /// Adds a workspace the API just returned (created, or joined through an invitation) and switches to it.
  void add(Workspace workspace) {
    if (!ref.mounted) return;
    _show([..._shown.where((w) => w.id != workspace.id), workspace]);
    ref.read(selectedWorkspaceIdProvider.notifier).set(workspace.id);
  }
}

final workspacesLoaderProvider = AsyncNotifierProvider<WorkspacesController, Owned<List<Workspace>>>(
  WorkspacesController.new,
);

/// The workspaces of the signed-in user: what every screen reads. Writes go through [workspacesLoaderProvider].
final workspacesProvider = Provider<AsyncValue<List<Workspace>>>(
  (ref) => _onlyOf(ref.watch(workspacesLoaderProvider), ref.watch(_userIdProvider)),
);

/// The workspace every tenant call is made in (the `X-Workspace-Id` header): the one picked on this phone, else the
/// one the API says was open last, else the oldest. Null when the user has no workspace yet.
final currentWorkspaceIdProvider = Provider<String?>((ref) {
  final selected = ref.watch(selectedWorkspaceIdProvider);
  final workspaces = ref.watch(workspacesProvider).value;
  // Until the list is known, trust what was picked, so the home screen can load beside the list.
  if (workspaces == null) return selected;
  if (workspaces.any((w) => w.id == selected)) return selected;
  final last = ref.watch(sessionProvider.select((s) => s.user?.lastWorkspaceId));
  if (workspaces.any((w) => w.id == last)) return last;
  return workspaces.isEmpty ? null : workspaces.first.id;
});

final currentWorkspaceProvider = Provider<Workspace?>((ref) {
  final id = ref.watch(currentWorkspaceIdProvider);
  final workspaces = ref.watch(workspacesProvider).value ?? const <Workspace>[];
  for (final workspace in workspaces) {
    if (workspace.id == id) return workspace;
  }
  return null;
});

// ---------------------------------------------------------------------------------------------------------------
// Capabilities

/// Loads `GET /me/capabilities` for the current workspace: again on every workspace switch, when something that
/// changes them was saved ([refresh]), and when the API answers `403 module_disabled`. The last answer per
/// workspace is kept for display when the API cannot be reached.
class CapabilitiesLoader extends AsyncNotifier<Owned<Capabilities?>> {
  /// Another person in the same workspace holds other rights, so the owner is both.
  static String owner(String userId, String? workspaceId) => '$userId/${workspaceId ?? ''}';

  @override
  Future<Owned<Capabilities?>> build() async {
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    final owner = CapabilitiesLoader.owner(userId, workspaceId);
    if (userId.isEmpty || workspaceId == null) return (owner: owner, value: null);
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final cacheName = 'capabilities.$workspaceId';
    try {
      final json = await ref.read(workspaceApiProvider).capabilitiesRaw();
      if (session.isUser(userId)) unawaited(cache.write(cacheName, json));
      return (owner: owner, value: WorkspaceApi.parseCapabilities(json));
    } on ApiFailure catch (failure) {
      if (failure is ForbiddenFailure && failure.code == 'workspace_forbidden') {
        // No longer a member of it: the list is stale, and another workspace becomes the current one.
        ref.invalidate(workspacesLoaderProvider);
        rethrow;
      }
      final cached = failure is UnauthenticatedFailure ? null : cache.read(cacheName);
      if (cached == null) rethrow;
      return (owner: owner, value: WorkspaceApi.parseCapabilities(cached, fromCache: true));
    }
  }

  Future<void> refresh() async {
    ref.invalidateSelf();
    await future;
  }
}

final capabilitiesLoaderProvider = AsyncNotifierProvider<CapabilitiesLoader, Owned<Capabilities?>>(
  CapabilitiesLoader.new,
);

/// The capabilities of the current workspace: what every screen reads to decide what to show (CLAUDE.md rule 6).
/// While another workspace's answer is still loading, this is loading too: the app never shows one workspace with
/// the navigation of another.
final capabilitiesProvider = Provider<AsyncValue<Capabilities?>>(
  (ref) => _onlyOf(
    ref.watch(capabilitiesLoaderProvider),
    CapabilitiesLoader.owner(ref.watch(_userIdProvider), ref.watch(currentWorkspaceIdProvider)),
  ),
);

/// Whether the member holds [permission] in the current workspace. False while the capabilities are unknown.
final canProvider = Provider.family<bool, String>(
  (ref, permission) => ref.watch(capabilitiesProvider).value?.can(permission) ?? false,
);

// ---------------------------------------------------------------------------------------------------------------
// The app lock

final biometricAuthenticatorProvider = Provider<BiometricAuthenticator>((ref) => PlatformBiometricAuthenticator());

final pinHasherProvider = Provider<PinHasher>((ref) => PinHasher());

/// The clock on the wall; a test moves it.
final clockProvider = Provider<DateTime Function()>((ref) => DateTime.now);

/// The clock nobody can set, which the app lock measures with.
final bootClockProvider = Provider<BootClock>((ref) => const PlatformBootClock());

/// The app lock for the UI: the plain-Dart [AppLock] with its state published to widgets.
class AppLockController extends Notifier<LockSnapshot> {
  late AppLock _lock;

  @override
  LockSnapshot build() {
    _lock = AppLock(
      store: ref.watch(secureStoreProvider),
      marks: ref.watch(keyValueStoreProvider),
      biometrics: ref.watch(biometricAuthenticatorProvider),
      bootClock: ref.watch(bootClockProvider),
      hasher: ref.watch(pinHasherProvider),
      now: ref.watch(clockProvider),
      maxAttempts: AppConfig.lockMaxAttempts,
      initialTimeoutSeconds: AppConfig.lockAfterSeconds,
    );
    unawaited(_load());
    return _lock.snapshot;
  }

  Future<void> _load() async {
    final checkable = await _lock.load();
    if (!ref.mounted) return;
    // The session ends before the state is published, so the app never opens without its lock.
    if (!checkable) await _signOut();
    _publish();
  }

  Future<void> enable(String pin) async {
    await _lock.enable(pin);
    _publish();
  }

  Future<PinCheck> verifyPin(String pin) => _checked(_lock.verifyPin(pin));

  Future<PinCheck> disable(String pin) => _checked(_lock.disable(pin));

  Future<PinCheck> changePin(String currentPin, String newPin) => _checked(_lock.changePin(currentPin, newPin));

  Future<PinCheck> unlockWithPin(String pin) => _checked(_lock.unlockWithPin(pin));

  Future<bool> unlockWithBiometrics(BiometricPrompt prompt) async {
    final unlocked = await _lock.unlockWithBiometrics(prompt);
    _publish();
    return unlocked;
  }

  Future<PinCheck> enableBiometric(String pin) => _checked(_lock.enableBiometric(pin));

  Future<void> disableBiometric() async {
    await _lock.disableBiometric();
    _publish();
  }

  bool needsPinForTimeout(int seconds) => _lock.needsPinForTimeout(seconds);

  Future<PinCheck> setTimeoutSeconds(int seconds, {String? pin}) =>
      _checked(_lock.setTimeoutSeconds(seconds, pin: pin));

  void appBackgrounded() => _lock.appBackgrounded();

  /// Published twice: at once, so the app is covered or locked in the same frame, and when the time away is known.
  Future<void> appResumed() async {
    final decided = _lock.appResumed();
    _publish();
    await decided;
    _publish();
  }

  /// Called by the session on sign-out.
  Future<void> reset() async {
    await _lock.reset();
    _publish();
  }

  Future<PinCheck> _checked(Future<PinCheck> pending) async {
    final check = await pending;
    _publish();
    // Too many wrong PINs: the app stays locked until the session is gone.
    if (check == PinCheck.tooManyAttempts) await _signOut();
    return check;
  }

  Future<void> _signOut() => ref.read(sessionProvider.notifier).signOut();

  void _publish() {
    if (ref.mounted) state = _lock.snapshot;
  }
}

final appLockProvider = NotifierProvider<AppLockController, LockSnapshot>(AppLockController.new);
