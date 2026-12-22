import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/session/session_providers.dart';
import '../../core/theme/app_theme.dart';
import 'lock_screen.dart';

/// Puts the lock in front of the whole app, above the navigator, so no screen, sheet or dialog shows through.
/// It watches the app's lifecycle: going to the background starts the clock, coming back asks the lock whether the
/// time is up. While the app is not in front, a plain cover hides the content from the app switcher.
class LockGate extends ConsumerStatefulWidget {
  const LockGate({super.key, required this.child});

  final Widget child;

  @override
  ConsumerState<LockGate> createState() => _LockGateState();
}

class _LockGateState extends ConsumerState<LockGate> with WidgetsBindingObserver {
  bool _inFront = true;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final lock = ref.read(appLockProvider.notifier);
    switch (state) {
      case AppLifecycleState.resumed:
        unawaited(lock.appResumed());
        setState(() => _inFront = true);
      case AppLifecycleState.inactive:
        // The app switcher, a system dialog, a call: not in the background yet, but no longer in front.
        setState(() => _inFront = false);
      case AppLifecycleState.hidden:
      case AppLifecycleState.paused:
      case AppLifecycleState.detached:
        lock.appBackgrounded();
        setState(() => _inFront = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final signedIn = ref.watch(sessionProvider.select((s) => s.isSignedIn));
    final lock = ref.watch(appLockProvider);
    final locked = signedIn && lock.ready && lock.locked;
    // Show nothing until the lock's settings are read, until it knows how long the app was away, and, with the lock on,
    // while the app is not in front.
    final covered = signedIn && (!lock.ready || lock.checking || (lock.enabled && !_inFront));

    ref.listen(appLockProvider.select((s) => s.locked), (previous, next) {
      // A keyboard left open under the lock screen would still take typing.
      if (next) FocusManager.instance.primaryFocus?.unfocus();
    });

    return Stack(
      fit: StackFit.expand,
      children: [
        ExcludeSemantics(
          excluding: locked || covered,
          child: IgnorePointer(ignoring: locked || covered, child: widget.child),
        ),
        if (covered && !locked) const ColoredBox(key: Key('lock-cover'), color: AppColors.ground),
        if (locked) const LockScreen(),
      ],
    );
  }
}
