import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../app/locale_controller.dart';
import '../../../core/api/api_failure.dart';
import '../../projects/projects_feature.dart' show Loaded, WorkRecordLoader, onlyOf, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show isLost;
import '../data/notifications_api.dart';
import '../domain/preferences.dart';
import '../domain/push_device.dart';
import 'push_controller.dart';

class PreferencesLoader extends WorkRecordLoader<NotificationPreferences> {
  @override
  bool get isOfOneWorkspace => false;

  /// The names of the groups come in the language of the question.
  @override
  void listen() => ref.listen(languageCodeProvider, (_, _) => ref.invalidateSelf());

  @override
  Future<NotificationPreferences> fetch(bool Function() goOn) async =>
      NotificationPreferences.fromJson(await ref.read(notificationsApiProvider).preferencesRaw());
}

final preferencesLoaderProvider =
    AsyncNotifierProvider.autoDispose<PreferencesLoader, ({String owner, Loaded<NotificationPreferences> value})>(
      PreferencesLoader.new,
    );

/// Saves each change at once, one request after the other. What is changed while one is on its way goes with the next,
/// so an answer never undoes a newer change. The state is what the API has not confirmed yet.
class PreferencesSaver extends Notifier<PreferenceEdits> {
  /// Which touch of a switch a value comes from.
  final _touched = <PreferenceKey, int>{};
  int _touches = 0;
  bool _saving = false;
  void Function(ApiFailure failure)? _tell;

  @override
  PreferenceEdits build() {
    ref.watch(workOwnerProvider);
    _touched.clear();
    return const {};
  }

  /// [tell] hears why it was not saved, also after the page was left. By then the old value is there again.
  void change(PreferenceKey key, Object value, {required void Function(ApiFailure failure) tell}) {
    _touched[key] = ++_touches;
    _tell = tell;
    state = {...state, key: value};
    if (!_saving) unawaited(_save(ref.read(workOwnerProvider)));
  }

  Future<void> _save(String owner) async {
    _saving = true;
    // The answers are for this page; leaving it does not stop a change that is on its way.
    final open = ref.listen(preferencesLoaderProvider, (_, _) {});
    // Changes of another workspace start in [change] by themselves.
    bool goesOn() => ref.mounted && ref.read(workOwnerProvider) == owner;
    try {
      while (goesOn() && state.isNotEmpty) {
        final edits = state;
        final touched = {..._touched};
        ApiFailure? failed;
        NotificationPreferences? saved;
        try {
          saved = NotificationPreferences.fromJson(
            await ref.read(notificationsApiProvider).savePreferences(editsToJson(edits)),
          );
        } on ApiFailure catch (failure) {
          failed = failure;
        }
        if (failed != null) _tell?.call(failed);
        if (!goesOn()) break;
        final loader = ref.read(preferencesLoaderProvider.notifier);
        final isLoading = ref.read(preferencesLoaderProvider).isLoading;
        if (saved != null) loader.put(owner, saved);
        // A question from before the change may bring the old values, and a lost answer leaves open what is saved now.
        if (saved != null ? isLoading : isLost(failed!)) ref.invalidate(preferencesLoaderProvider);
        // What was not touched again meanwhile is decided.
        state = {
          for (final MapEntry(:key, :value) in state.entries)
            if (_touched[key] != touched[key]) key: value,
        };
      }
    } finally {
      open.close();
      _saving = false;
      if (ref.mounted && state.isNotEmpty) unawaited(_save(ref.read(workOwnerProvider)));
    }
  }
}

final preferencesSaverProvider = NotifierProvider<PreferencesSaver, PreferenceEdits>(PreferencesSaver.new);

/// What the member is told about, with what they just changed.
final preferencesProvider = Provider.autoDispose<AsyncValue<Loaded<NotificationPreferences>>>((ref) {
  final edits = ref.watch(preferencesSaverProvider);
  return onlyOf(
    ref.watch(preferencesLoaderProvider),
    ref.watch(workOwnerProvider),
  ).whenData((loaded) => (value: loaded.value.withEdits(edits), stale: loaded.stale));
});

// ---------------------------------------------------------------------------------------------------------------
// Devices

class DevicesLoader extends WorkRecordLoader<List<PushDevice>> {
  @override
  bool get isOfOneWorkspace => false;

  @override
  void listen() {}

  @override
  Future<List<PushDevice>> fetch(bool Function() goOn) => ref.read(pushControllerProvider.notifier).devices();
}

final pushDevicesLoaderProvider =
    AsyncNotifierProvider.autoDispose<DevicesLoader, ({String owner, Loaded<List<PushDevice>> value})>(
      DevicesLoader.new,
    );

/// Where the user gets push, this device first.
final pushDevicesProvider = Provider.autoDispose<AsyncValue<Loaded<List<PushDevice>>>>(
  (ref) => onlyOf(ref.watch(pushDevicesLoaderProvider), ref.watch(workOwnerProvider)).whenData(
    (loaded) => (
      value: [
        ...loaded.value.where((device) => device.isCurrent),
        ...loaded.value.where((device) => !device.isCurrent),
      ],
      stale: loaded.stale,
    ),
  ),
);
