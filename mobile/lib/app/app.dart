import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/session/session_providers.dart';
import '../core/theme/app_theme.dart';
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
  @override
  void initState() {
    super.initState();
    // Registered before the navigator's own observer, so it hears the back button first.
    WidgetsBinding.instance.addObserver(this);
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

  @override
  Widget build(BuildContext context) {
    final features = ref.watch(featuresProvider);
    return MaterialApp(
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
        if (invitationTokenFrom(initialRoute) case final token?)
          MaterialPageRoute<void>(builder: (_) => AcceptInvitationScreen(initialToken: token)),
      ],
      onGenerateRoute: (settings) {
        // An invitation link opened while the app runs (`/invites/<token>`).
        final token = invitationTokenFrom(settings.name);
        return MaterialPageRoute<void>(
          builder: (_) => token == null ? const RootGate() : AcceptInvitationScreen(initialToken: token),
        );
      },
    );
  }
}
