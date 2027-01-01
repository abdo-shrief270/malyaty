import 'dart:async';
import 'dart:convert';

import 'package:crypto/crypto.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../app/app_strings.dart';
import '../../../app/feature.dart';
import '../../../app/locale_controller.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/push/push_service.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/storage_providers.dart';
import '../data/notifications_api.dart';
import '../domain/push_device.dart';
import 'notifications_providers.dart';
import 'preferences_providers.dart';

/// Whether this phone gets reminders.
enum PushStatus {
  /// Not set up for this kind of phone, or nobody knows yet: the app does not speak of it.
  unavailable,

  /// It can, and the user has not turned it on.
  off,
  on,

  /// Turned on, but the phone does not let the app show anything.
  refused,
}

/// What came of turning it on.
enum TurnedOn { yes, refused, failed }

class PushState {
  const PushState({this.status = PushStatus.unavailable, this.isAnyOffered = true});

  final PushStatus status;

  /// False once the API said that no device at all can get push, a browser neither.
  final bool isAnyOffered;
}

/// What the phone remembers about push, in plain storage: none of it is secret. It outlives the session, because after
/// signing out there may still be an address to delete.
class PushMemory {
  const PushMemory({this.isOn = false, this.hasAddress = false, this.options, this.told});

  factory PushMemory.read(String? stored) {
    if (stored == null) return const PushMemory();
    try {
      final json = asJson(jsonDecode(stored));
      final told = asJson(json['told']);
      return PushMemory(
        isOn: asBool(json['on']),
        hasAddress: asBool(json['address']),
        options: PushOptions.fromJson(asJson(json['options'])),
        told: told.isEmpty ? null : (address: asString(told['address']), language: asString(told['language'])),
      );
    } on FormatException {
      return const PushMemory();
    }
  }

  static const key = 'push.phone';

  /// The user wants reminders on this phone, whoever is signed in.
  final bool isOn;

  /// The service may have an address for this phone.
  final bool hasAddress;
  final PushOptions? options;

  /// What the API was told last in this session. Null when it has to be told. The address is only a fingerprint here.
  final Told? told;

  PushMemory copyWith({bool? isOn, bool? hasAddress, PushOptions? options}) => PushMemory(
    isOn: isOn ?? this.isOn,
    hasAddress: hasAddress ?? this.hasAddress,
    options: options ?? this.options,
    told: told,
  );

  PushMemory withTold(Told? told) => PushMemory(isOn: isOn, hasAddress: hasAddress, options: options, told: told);

  String encode() => jsonEncode({
    'on': isOn,
    'address': hasAddress,
    'options': ?options?.toJson(),
    if (told case (:final address, :final language)) 'told': {'address': address, 'language': language},
  });
}

typedef Told = ({String address, String language});

/// Push on this phone (docs: the README of the app). Firebase is started only once the user wants reminders here, or to
/// delete an address that was left. While somebody is signed in the API has the address; when the session ends, it is
/// deleted on the phone first.
class PushController extends Notifier<PushState> {
  late PushMemory _memory;

  /// Goes up with each session: what was begun in an earlier one does nothing any more.
  int _session = 0;

  /// What [_sessionChanged] heard last.
  (SessionStatus, String?)? _heard;

  /// Nobody was signed in at some moment since the app started.
  bool _wasSignedOut = false;

  /// The session in which the devices were last looked at, for whether this phone is still one of them.
  int? _looked;
  Future<void>? _telling;

  /// Getting and deleting an address take turns.
  Future<void> _turn = Future.value();
  final _subscriptions = <StreamSubscription<void>>[];

  /// The user went to the phone's settings to allow it.
  bool _waitsForPhone = false;
  PushConfig? _config;

  PushService get _push => ref.read(pushServiceProvider);
  NotificationsApi get _api => ref.read(notificationsApiProvider);
  bool get _isSignedIn => ref.read(sessionProvider).isSignedIn;

  @override
  PushState build() {
    _memory = PushMemory.read(ref.read(keyValueStoreProvider).read(PushMemory.key));
    ref
      ..listen(sessionProvider.select((s) => (s.status, s.user?.id)), (_, now) => _sessionChanged(now))
      // The text of a push is written in the language that goes with the address.
      ..listen(languageCodeProvider, (_, _) => unawaited(_keepUp()))
      ..onDispose(() {
        for (final subscription in _subscriptions) {
          unawaited(subscription.cancel());
        }
      });
    // After `build`, as it may change the state.
    unawaited(
      Future(() {
        if (!ref.mounted) return;
        final session = ref.read(sessionProvider);
        _sessionChanged((session.status, session.user?.id));
      }),
    );
    return const PushState();
  }

  Future<void> _remember(PushMemory memory) async {
    final isNew = memory.encode() != _memory.encode();
    _memory = memory;
    if (isNew) await ref.read(keyValueStoreProvider).write(PushMemory.key, memory.encode());
  }

  void _sessionChanged((SessionStatus, String?) now) {
    if (now == _heard) return;
    _heard = now;
    switch (now.$1) {
      case SessionStatus.signedOut:
        _wasSignedOut = true;
        _session++;
        unawaited(_remember(_memory.withTold(null)));
        _waitsForPhone = false;
        _config = null;
        state = const PushState();
        unawaited(_forgetAddress(clear: true));
      case SessionStatus.signedIn:
        _session++;
        unawaited(_keepUp());
      case SessionStatus.restoring || SessionStatus.unreachable:
        // A tap on a push may have started the app: it waits in [PushTaps] until somebody is there.
        if (_memory.isOn) unawaited(_startQuietly());
    }
  }

  /// The app is in front again: the phone's settings may be others now, and what failed before is tried again.
  void resumed() {
    if (_isSignedIn) {
      unawaited(_keepUp());
    } else if (ref.read(sessionProvider).status == SessionStatus.signedOut) {
      unawaited(_forgetAddress());
    }
  }

  // ---------------------------------------------------------------------------------------------------------------
  // The service

  /// Starts it and listens. Throws a [PushFailure].
  Future<void> _start(PushOptions options) async {
    await _push.start(options);
    if (!ref.mounted || _subscriptions.isNotEmpty) return;
    _subscriptions.addAll([
      _push.addresses.listen((address) {
        if (_isSignedIn && _memory.isOn) unawaited(_tellQuietly(address, _session));
      }),
      _push.opened.listen((message) => ref.read(openedPushProvider.notifier).open(message)),
      _push.arrived.listen(ref.read(arrivedPushProvider.notifier).came),
    ]);
    final first = await _push.openedAppWith();
    // Somebody who signs in only now did not tap on it.
    if (first != null && ref.mounted && !_wasSignedOut) {
      ref.read(openedPushProvider.notifier).open(first);
    }
  }

  Future<bool> _startQuietly() async {
    final options = _memory.options;
    if (options == null) return false;
    try {
      await _start(options);
      return true;
    } on PushFailure {
      return false;
    }
  }

  /// Makes the state true again, and tells the API the address when it may not know it. Fails quietly: the next start or
  /// the next look at the app tries again.
  Future<void> _keepUp() async {
    final session = _session;
    bool isOver() => !ref.mounted || session != _session || !_isSignedIn;
    if (!_isSignedIn) return;
    // A tap that started the app is there before the API answers.
    if (_memory.isOn) await _startQuietly();
    if (isOver()) return;
    try {
      _config ??= PushConfig.fromJson(await _api.pushConfig(), platform: ref.read(deviceIdentityProvider).platform);
    } on ApiFailure {
      // What the phone knew last still counts.
    }
    if (isOver()) return;
    final config = _config;
    final options = config == null ? _memory.options : config.phone;
    void show(PushStatus status) => state = PushState(status: status, isAnyOffered: config?.isOffered ?? true);
    if (options == null) {
      show(PushStatus.unavailable);
      // It was set up once and is not any more: the next start of the app starts nothing.
      await _forgetAddress();
      if (!_memory.hasAddress) await _remember(PushMemory(isOn: _memory.isOn));
      return;
    }
    if (!_memory.isOn && !_waitsForPhone) {
      show(PushStatus.off);
      // What could not be deleted when it was turned off.
      return _forgetAddress();
    }
    await _remember(_memory.copyWith(options: options));
    try {
      await _start(options);
      final permission = await _push.permission();
      if (isOver()) return;
      if (permission != PushPermission.given) return show(PushStatus.refused);
      if (_waitsForPhone) {
        _waitsForPhone = false;
        await _remember(_memory.copyWith(isOn: true));
      }
      // Or turned off meanwhile.
      if (isOver() || !_memory.isOn) return;
      show(PushStatus.on);
      await _register(session);
    } on PushFailure {
      // Without the service there is no way to know: what the user chose is shown.
      if (!isOver()) show(PushStatus.on);
    } on ApiFailure {
      // Tried again later.
    }
  }

  // ---------------------------------------------------------------------------------------------------------------
  // The address

  /// Runs [work] after what is at the address already.
  Future<T> _inTurn<T>(Future<T> Function() work) {
    final result = _turn.then((_) => work());
    _turn = result.then<void>((_) {}, onError: (_) {});
    return result;
  }

  Future<void> _register(int session) async {
    final language = ref.read(languageCodeProvider);
    await _push.nameChannel(
      AppStrings(Locale(language), ref.read(featuresProvider).strings).t('notifications.channel'),
    );
    final address = await _inTurn(() async {
      if (!ref.mounted || session != _session) return null;
      // Written before there is one: whatever happens now, it is deleted when the session ends.
      await _remember(_memory.copyWith(hasAddress: true));
      return _push.address();
    });
    if (address != null) await _tell(address, session);
  }

  /// Tells the API where this phone is reached: once for each session, address and language, also over several starts of
  /// the app. Otherwise a phone that was removed from the list on another device would come back by itself.
  Future<void> _tell(String address, int session) async {
    // The service says a new address twice: as the answer, and as news.
    while (_telling != null) {
      await _telling;
    }
    if (!ref.mounted || session != _session) return;
    final news = (address: _fingerprint(address), language: ref.read(languageCodeProvider));
    final done = Completer<void>();
    _telling = done.future;
    try {
      // The same address as before: it may have been removed on another device. That is what the user wants.
      if (_memory.told case final told? when told.address == news.address) {
        if (_looked != session || told != news) {
          try {
            await devices();
          } on ApiFailure {
            // Without news there is nothing to tell either. The next look at the app asks again.
            if (told == news) return;
            rethrow;
          }
        }
        if (_memory.told != told || told == news) return;
      }
      await _api.register(address: address, language: news.language);
      if (ref.mounted && session == _session) {
        _looked = session;
        await _remember(_memory.withTold(news));
        ref.invalidate(pushDevicesLoaderProvider);
      }
    } finally {
      _telling = null;
      done.complete();
    }
  }

  /// Who is signed in is part of it, so that it never counts for somebody else.
  String _fingerprint(String address) =>
      sha256.convert(utf8.encode('${ref.read(sessionProvider).user?.id} $address')).toString();

  /// The devices of the user. When this phone was told of and is not among them, somebody removed it on another one: then
  /// it is off here too, and can be turned on again.
  Future<List<PushDevice>> devices() async {
    final session = _session;
    final told = _memory.told;
    final found = await _api.devices();
    if (!ref.mounted || session != _session) return found;
    _looked = session;
    if (told != null && told == _memory.told && !found.any((device) => device.isCurrent)) await turnedOff();
    return found;
  }

  Future<void> _tellQuietly(String address, int session) async {
    try {
      await _tell(address, session);
    } on ApiFailure {
      // Tried again with the next look at the app.
    }
  }

  /// Deletes the address on the phone. Without a connection it is tried again each time the app comes to the front.
  Future<void> _forgetAddress({bool clear = false}) async {
    if (!_memory.hasAddress) return;
    final session = _session;
    if (clear) unawaited(_push.clearShown());
    await _inTurn(() async {
      // Somebody else signed in meanwhile: the API gives them the address, and takes it from the one before.
      if (!ref.mounted || session != _session || !_memory.hasAddress) return;
      final options = _memory.options;
      if (options != null) {
        try {
          await _push.start(options);
          await _push.deleteAddress();
        } on PushFailure {
          return;
        }
      }
      await _remember(_memory.copyWith(hasAddress: false));
    });
  }

  // ---------------------------------------------------------------------------------------------------------------
  // What the user does

  /// Turns reminders on for this phone. The only place that lets the system ask. Throws an [ApiFailure] when the API
  /// could not be told.
  Future<TurnedOn> turnOn() async {
    final session = _session;
    final options = _config?.phone ?? _memory.options;
    if (options == null) return TurnedOn.failed;
    try {
      await _start(options);
      final permission = await _push.askPermission();
      if (!ref.mounted || session != _session) return TurnedOn.failed;
      if (permission != PushPermission.given) {
        state = PushState(status: PushStatus.refused, isAnyOffered: state.isAnyOffered);
        return TurnedOn.refused;
      }
      await _remember(_memory.copyWith(isOn: true, options: options).withTold(null));
      await _register(session);
      if (!ref.mounted || session != _session) return TurnedOn.failed;
      state = PushState(status: PushStatus.on, isAnyOffered: state.isAnyOffered);
      return TurnedOn.yes;
    } on PushFailure {
      await _backToOff(session);
      return TurnedOn.failed;
    } on ApiFailure {
      await _backToOff(session);
      rethrow;
    }
  }

  /// Nothing half done stays: the phone would say that reminders come while nobody can send any.
  Future<void> _backToOff(int session) async {
    if (!ref.mounted || session != _session) return;
    await _remember(_memory.copyWith(isOn: false));
    if (ref.mounted && session == _session) {
      state = PushState(status: PushStatus.off, isAnyOffered: state.isAnyOffered);
    }
    unawaited(_forgetAddress());
  }

  /// Leads to where the phone lets the app show notifications. When the user comes back and has allowed it, it is on.
  Future<bool> openPhoneSettings() {
    _waitsForPhone = true;
    return _push.openPhoneSettings();
  }

  /// The user took this phone out of the list of devices.
  Future<void> turnedOff() async {
    _waitsForPhone = false;
    await _remember(_memory.copyWith(isOn: false).withTold(null));
    if (!ref.mounted) return;
    state = PushState(
      status: state.status == PushStatus.unavailable ? PushStatus.unavailable : PushStatus.off,
      isAnyOffered: state.isAnyOffered,
    );
    await _forgetAddress();
  }
}

final pushControllerProvider = NotifierProvider<PushController, PushState>(PushController.new);

// ---------------------------------------------------------------------------------------------------------------
// What comes in

/// The push somebody tapped on, until it is opened (`push_taps.dart`).
class OpenedPush extends Notifier<PushMessage?> {
  @override
  PushMessage? build() => null;

  void open(PushMessage message) => state = message;

  PushMessage? take() {
    final message = state;
    state = null;
    return message;
  }
}

final openedPushProvider = NotifierProvider<OpenedPush, PushMessage?>(OpenedPush.new);

/// Pushes that come while the app is in front. The bell and the list are asked for again, once for several at a time, and
/// nothing else is shown.
class ArrivedPush extends Notifier<void> {
  static const _pause = Duration(seconds: 1);
  Timer? _soon;

  @override
  void build() => ref.onDispose(() => _soon?.cancel());

  void came(PushMessage message) {
    final here = ref.read(currentWorkspaceIdProvider);
    if (here == null || (message.workspaceId != null && message.workspaceId != here)) return;
    _soon ??= Timer(_pause, () {
      _soon = null;
      if (ref.read(currentWorkspaceIdProvider) != null) {
        unawaited(ref.read(unreadProvider.notifier).refresh(now: true));
      }
    });
  }
}

final arrivedPushProvider = NotifierProvider<ArrivedPush, void>(ArrivedPush.new);
