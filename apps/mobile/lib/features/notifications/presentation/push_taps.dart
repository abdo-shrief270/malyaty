import 'dart:async';

import 'package:flutter/scheduler.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_navigator.dart';
import '../../../app/app_strings.dart';
import '../../../app/feature.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show isolate;
import 'notifications_providers.dart';
import 'notifications_screen.dart';
import 'push_controller.dart';
import 'targets.dart';

/// Everything of the notifications that does not wait for a screen: push on this phone, and a tap on one. Read once,
/// from the feature's `onStart`: its place among the listeners to the app's life is then behind the lock, which has to
/// know first that the app is back.
final pushTapsProvider = Provider<PushTaps>((ref) {
  final taps = PushTaps(ref);
  WidgetsBinding.instance.addObserver(taps);
  ref
    ..onDispose(() => WidgetsBinding.instance.removeObserver(taps))
    ..listen(pushControllerProvider, (_, _) {})
    ..listen(openedPushProvider, (_, _) => taps.look())
    ..listen(sessionProvider.select((s) => s.status), (_, _) => taps.look())
    ..listen(workspacesProvider, (_, _) => taps.look())
    ..listen(appLockProvider, (_, _) => taps.look());
  return taps;
});

/// Opens what a push is about once somebody is signed in, the app is in front, its lock is open and the workspaces are
/// there: a tap can also start the app.
class PushTaps with WidgetsBindingObserver {
  PushTaps(this._ref);

  final Ref _ref;
  bool _opening = false;

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state != AppLifecycleState.resumed) return;
    _ref.read(pushControllerProvider.notifier).resumed();
    unawaited(_ref.read(unreadProvider.notifier).refresh());
    look();
  }

  void look() {
    if (_opening || _ref.read(openedPushProvider) == null) return;
    final status = _ref.read(sessionProvider).status;
    // It was for whoever was signed in then.
    if (status == SessionStatus.signedOut) {
      // Not while the providers are still telling each other.
      unawaited(Future(() => _ref.mounted ? _ref.read(openedPushProvider.notifier).take() : null));
      return;
    }
    if (!_isReady) return;
    _opening = true;
    unawaited(
      _open().whenComplete(() {
        _opening = false;
        // Another one may have been tapped meanwhile.
        if (_ref.mounted) look();
      }),
    );
  }

  bool get _isReady {
    final lock = _ref.read(appLockProvider);
    final life = WidgetsBinding.instance.lifecycleState;
    return _ref.read(sessionProvider).status == SessionStatus.signedIn &&
        lock.ready &&
        !lock.checking &&
        !lock.locked &&
        (life == null || life == AppLifecycleState.resumed) &&
        _ref.read(workspacesProvider).hasValue &&
        _ref.read(appNavigatorProvider).currentState != null;
  }

  Future<void> _open() async {
    // The frame that shows the app, and not its lock or the sign of loading.
    await SchedulerBinding.instance.endOfFrame;
    if (!_ref.mounted || !_isReady) return;
    final message = _ref.read(openedPushProvider.notifier).take();
    if (message == null) return;
    if (!await _goTo(message.workspaceId)) return;
    final navigator = _ref.read(appNavigatorProvider).currentState;
    if (!_ref.mounted || !_isReady || navigator == null || !navigator.mounted) return;
    if (message.id case final id?) unawaited(_ref.read(notificationMarksProvider).readById(id));
    final open = targetOf(_ref.read(featuresProvider), message.kind, message.targetId) ?? openNotifications;
    unawaited(open(navigator.context));
  }

  /// Changes to the workspace the push is from. False when it cannot be, or the user wants to stay.
  Future<bool> _goTo(String? id) async {
    if (id == null || id == _ref.read(currentWorkspaceIdProvider)) return true;
    var name = _nameOf(id);
    if (name == null) {
      // The phone may only know the workspaces of its last start.
      try {
        _ref.invalidate(workspacesLoaderProvider);
        await _ref.read(workspacesLoaderProvider.future);
      } on ApiFailure {
        // Without a connection it cannot be opened either.
      }
      if (!_ref.mounted || !_isReady) return false;
      name = _nameOf(id);
    }
    final navigator = _ref.read(appNavigatorProvider).currentState;
    final context = navigator?.context;
    if (navigator == null || context == null || !context.mounted) return false;
    if (name == null) {
      showAppMessage(context, context.t('notifications.not_member'));
      return false;
    }
    // Something may be half typed there, and it belongs to the workspace that is left.
    if (navigator.canPop()) {
      final go = await showAppConfirm(
        context,
        title: context.t('notifications.other_workspace.title', {'name': isolate(name)}),
        message: context.t('notifications.other_workspace.help'),
        confirmLabel: context.t('notifications.other_workspace.go'),
        cancelLabel: context.t('leave.stay'),
      );
      if (!go || !_ref.mounted || !_isReady || !navigator.mounted) return false;
    }
    navigator.popUntil((route) => route.isFirst);
    _ref.read(selectedWorkspaceIdProvider.notifier).set(id);
    await SchedulerBinding.instance.endOfFrame;
    return _ref.mounted && _ref.read(currentWorkspaceIdProvider) == id;
  }

  String? _nameOf(String id) =>
      _ref.read(workspacesProvider).value?.where((workspace) => workspace.id == id).firstOrNull?.name;
}
