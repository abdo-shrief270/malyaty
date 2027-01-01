import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/session/session_providers.dart';
import '../core/theme/app_theme.dart';
import 'app_navigator.dart';
import '../core/widgets/leaving.dart';
import 'app_strings.dart';
import 'feature.dart';
import 'lock/lock_gate.dart';
import 'locale_controller.dart';
import 'root_gate.dart';
import 'settings/accept_invitation_screen.dart';

class App extends ConsumerStatefulWidget {
  const App({super.key});

  @override
  ConsumerState<App> createState() => _AppState();
}

class _AppState extends ConsumerState<App> with WidgetsBindingObserver {
  late final _navigator = ref.read(appNavigatorProvider);

  /// The app was out of sight, not only behind a dialog of the system.
  bool _away = false;

  /// When what the app shows was last asked for: as it opened, and as somebody came back to it.
  late DateTime _askedAt;

  /// What can have changed elsewhere is asked for again at most this often.
  static const _freshFor = Duration(minutes: 5);

  @override
  void initState() {
    super.initState();
    _askedAt = ref.read(clockProvider)();
    // Registered before the navigator's own observer, so it hears the back button first.
    WidgetsBinding.instance.addObserver(this);
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      for (final start in ref.read(featuresProvider).starts) {
        start(ref);
      }
    });
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  /// Android's back button on the lock screen leaves the app. It must not close the screens behind the lock.
  @override
  Future<bool> didPopRoute() async {
    if (!ref.read(sessionProvider).isSignedIn || !ref.read(appLockProvider).locked) return false;
    await SystemNavigator.pop();
    return true;
  }

  /// An address that reaches the running app. An invitation (`/invites/<token>`) opens on top of what is there; any
  /// other address, or a damaged one, only brings the app to the front.
  @override
  Future<bool> didPushRouteInformation(RouteInformation routeInformation) async {
    final token = invitationTokenFrom(routeInformation.uri.toString());
    if (token != null) unawaited(_navigator.currentState?.push(_invitation(token)));
    return true;
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.hidden) _away = true;
    if (state != AppLifecycleState.resumed || !_away) return;
    _away = false;
    if (!ref.read(sessionProvider).isSignedIn) return;
    unawaited(ref.read(sessionProvider.notifier).refreshQuietly());
    _askAgain();
  }

  /// Loads again what may have changed on the web or by another member while nobody looked. What is on the screen stays
  /// until the answers are there. Never under something that is being typed: then the next return does it.
  void _askAgain() {
    final now = ref.read(clockProvider)();
    // `abs`: somebody can set the clock of the phone back.
    if (now.difference(_askedAt).abs() < _freshFor || _isTyping || isAnythingUnsaved) return;
    _askedAt = now;
    ref.invalidate(capabilitiesLoaderProvider);
    for (final comeBack in ref.read(featuresProvider).returns) {
      comeBack(ref);
    }
  }

  static bool get _isTyping =>
      FocusManager.instance.primaryFocus?.context?.findAncestorWidgetOfExactType<EditableText>() != null;

  static Route<void> _invitation(String token) =>
      MaterialPageRoute<void>(builder: (_) => AcceptInvitationScreen(initialToken: token));

  @override
  Widget build(BuildContext context) {
    final features = ref.watch(featuresProvider);
    return MaterialApp(
      navigatorKey: _navigator,
      onGenerateTitle: (context) => AppStrings.of(context).t('app.name'),
      debugShowCheckedModeBanner: false,
      theme: buildAppTheme(),
      locale: ref.watch(localeProvider),
      supportedLocales: AppStrings.supportedLocales,
      localizationsDelegates: [AppStringsDelegate(features.strings), ...GlobalMaterialLocalizations.delegates],
      // A phone in any other language gets Arabic, the first supported locale.
      localeResolutionCallback: (device, supported) =>
          supported.firstWhere((l) => l.languageCode == device?.languageCode, orElse: () => supported.first),
      // The lock sits above the navigator, in front of every route.
      builder: (context, child) => LockGate(child: child ?? const SizedBox.shrink()),
      onGenerateInitialRoutes: (initialRoute) => [
        MaterialPageRoute<void>(builder: (_) => const RootGate()),
        // An invitation link that opened the app: its screen goes on top of the root.
        if (invitationTokenFrom(initialRoute) case final token?) _invitation(token),
      ],
      // The app opens its screens by themselves, not by name; addresses arrive in `didPushRouteInformation`.
      onGenerateRoute: (_) => null,
    );
  }
}
