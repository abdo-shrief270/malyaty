import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

import '../../app/app_config.dart';
import '../../app/locale_controller.dart';
import '../api/api_client.dart';
import '../api/api_failure.dart';
import '../lock/app_lock.dart';
import '../lock/biometric_authenticator.dart';
import '../lock/pin_hasher.dart';
import '../storage/display_cache.dart';
import '../storage/storage_providers.dart';
import 'auth_api.dart';
import 'capabilities.dart';
import 'device_identity.dart';
import 'session_controller.dart';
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

// ---------------------------------------------------------------------------------------------------------------
// The session

final sessionProvider = NotifierProvider<SessionController, SessionState>(SessionController.new);

/// The signed-in user, or null.
final currentUserProvider = Provider<User?>((ref) => ref.watch(sessionProvider.select((s) => s.user)));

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
class WorkspacesController extends AsyncNotifier<List<Workspace>> {
  static const cacheName = 'workspaces';

  @override
  Future<List<Workspace>> build() async {
    final userId = ref.watch(sessionProvider.select((s) => s.isSignedIn ? s.user?.id : null));
    if (userId == null) return const [];
    final cache = ref.read(displayCacheProvider);
    try {
      final json = await ref.read(workspaceApiProvider).listRaw();
      unawaited(cache.write(cacheName, json));
      return WorkspaceApi.parseList(json);
    } on ApiFailure catch (failure) {
      final cached = failure is UnauthenticatedFailure ? null : cache.read(cacheName);
      if (cached == null) rethrow;
      return WorkspaceApi.parseList(cached);
    }
  }

  Future<void> refresh() async {
    ref.invalidateSelf();
    await future;
  }

  /// `POST /workspaces`, then switches to the new workspace.
  Future<Workspace> create({required String type, required String name, String? baseCurrency}) async {
    final workspace = await ref.read(workspaceApiProvider).create(type: type, name: name, baseCurrency: baseCurrency);
    add(workspace);
    return workspace;
  }

  /// Adds a workspace the API just returned (created, or joined through an invitation) and switches to it.
  void add(Workspace workspace) {
    if (!ref.mounted) return;
    final current = state.value ?? const <Workspace>[];
    state = AsyncData([...current.where((w) => w.id != workspace.id), workspace]);
    ref.read(selectedWorkspaceIdProvider.notifier).set(workspace.id);
  }
}

final workspacesProvider = AsyncNotifierProvider<WorkspacesController, List<Workspace>>(WorkspacesController.new);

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
class CapabilitiesLoader extends AsyncNotifier<Capabilities?> {
  @override
  Future<Capabilities?> build() async {
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    if (workspaceId == null) return null;
    final cache = ref.read(displayCacheProvider);
    final cacheName = 'capabilities.$workspaceId';
    try {
      final json = await ref.read(workspaceApiProvider).capabilitiesRaw();
      unawaited(cache.write(cacheName, json));
      return WorkspaceApi.parseCapabilities(json);
    } on ApiFailure catch (failure) {
      if (failure is ForbiddenFailure && failure.code == 'workspace_forbidden') {
        // No longer a member of it: the list is stale, and another workspace becomes the current one.
        ref.invalidate(workspacesProvider);
        rethrow;
      }
      final cached = failure is UnauthenticatedFailure ? null : cache.read(cacheName);
      if (cached == null) rethrow;
      return WorkspaceApi.parseCapabilities(cached, fromCache: true);
    }
  }

  Future<void> refresh() async {
    ref.invalidateSelf();
    await future;
  }
}

final capabilitiesLoaderProvider = AsyncNotifierProvider<CapabilitiesLoader, Capabilities?>(CapabilitiesLoader.new);

/// The capabilities of the current workspace: what every screen reads to decide what to show (CLAUDE.md rule 6).
/// While another workspace's answer is still loading, this is loading too: the app never shows one workspace with
/// the navigation of another.
final capabilitiesProvider = Provider<AsyncValue<Capabilities?>>((ref) {
  final workspaceId = ref.watch(currentWorkspaceIdProvider);
  final loaded = ref.watch(capabilitiesLoaderProvider);
  final capabilities = loaded.value;
  if (capabilities != null && capabilities.workspaceId != workspaceId) return const AsyncLoading();
  return loaded;
});

/// Whether the member holds [permission] in the current workspace. False while the capabilities are unknown.
final canProvider = Provider.family<bool, String>(
  (ref, permission) => ref.watch(capabilitiesProvider).value?.can(permission) ?? false,
);

// ---------------------------------------------------------------------------------------------------------------
// The app lock

final biometricAuthenticatorProvider = Provider<BiometricAuthenticator>((ref) => PlatformBiometricAuthenticator());

final pinHasherProvider = Provider<PinHasher>((ref) => PinHasher());

/// The clock of the app lock; a test moves it forward.
final clockProvider = Provider<DateTime Function()>((ref) => DateTime.now);

/// The app lock for the UI: the plain-Dart [AppLock] with its state published to widgets.
class AppLockController extends Notifier<LockSnapshot> {
  late AppLock _lock;

  @override
  LockSnapshot build() {
    _lock = AppLock(
      store: ref.watch(secureStoreProvider),
      biometrics: ref.watch(biometricAuthenticatorProvider),
      hasher: ref.watch(pinHasherProvider),
      now: ref.watch(clockProvider),
      maxAttempts: AppConfig.lockMaxAttempts,
      initialTimeoutSeconds: AppConfig.lockAfterSeconds,
    );
    unawaited(_load());
    return _lock.snapshot;
  }

  Future<void> _load() async {
    final readable = await _lock.load();
    if (!ref.mounted) return;
    _publish();
    // A lock that cannot be read cannot be checked: the session ends rather than open without it.
    if (!readable) await _signOut();
  }

  Future<void> enable(String pin, {bool biometric = false}) async {
    await _lock.enable(pin, biometric: biometric);
    _publish();
  }

  Future<PinCheck> disable(String pin) => _checked(_lock.disable(pin));

  Future<PinCheck> changePin(String currentPin, String newPin) => _checked(_lock.changePin(currentPin, newPin));

  Future<PinCheck> unlockWithPin(String pin) => _checked(_lock.unlockWithPin(pin));

  Future<bool> unlockWithBiometrics(BiometricPrompt prompt) async {
    final unlocked = await _lock.unlockWithBiometrics(prompt);
    _publish();
    return unlocked;
  }

  Future<bool> setBiometric(bool on) async {
    final result = await _lock.setBiometric(on);
    _publish();
    return result;
  }

  Future<void> setTimeoutSeconds(int seconds) async {
    await _lock.setTimeoutSeconds(seconds);
    _publish();
  }

  void appBackgrounded() => _lock.appBackgrounded();

  void appResumed() {
    _lock.appResumed();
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
    // Too many wrong PINs: the lock is gone and so is the session.
    if (check == PinCheck.tooManyAttempts) await _signOut();
    return check;
  }

  Future<void> _signOut() => ref.read(sessionProvider.notifier).signOut();

  void _publish() {
    if (ref.mounted) state = _lock.snapshot;
  }
}

final appLockProvider = NotifierProvider<AppLockController, LockSnapshot>(AppLockController.new);
