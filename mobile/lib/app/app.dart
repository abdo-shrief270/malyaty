import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/theme/app_theme.dart';
import 'app_strings.dart';
import 'feature.dart';
import 'lock/lock_gate.dart';
import 'locale_controller.dart';
import 'root_gate.dart';
import 'settings/accept_invitation_screen.dart';

class App extends ConsumerWidget {
  const App({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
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
