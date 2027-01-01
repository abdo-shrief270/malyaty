import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/session/session_providers.dart';
import '../core/widgets/widgets.dart';
import 'app_strings.dart';
import 'auth/confirm_email_screen.dart';
import 'auth/sign_in_screen.dart';
import 'feature.dart';
import 'settings/accept_invitation_screen.dart';
import 'shell/shell_screen.dart';
import 'workspace/create_workspace_screen.dart';

/// The first route of the app. It shows what the session calls for: the sign-in screen, "confirm your email" right
/// after registering, the first-workspace screen for a user without one, or the shell.
class RootGate extends ConsumerWidget {
  const RootGate({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    // Signing in or out anywhere (a pushed register screen, a 401 deep inside a feature) returns to this route.
    ref.listen(sessionProvider.select((s) => s.status), (previous, next) {
      // At a cold start there is nothing to leave: what lies on top is the invitation whose link opened the app.
      if (previous == SessionStatus.restoring || previous == next) return;
      Navigator.of(context).popUntil((route) => route.isFirst);
    });

    final session = ref.watch(sessionProvider);
    switch (session.status) {
      case SessionStatus.restoring:
        return const _Splash();
      case SessionStatus.unreachable:
        return _Unreachable(
          onRetry: () => ref.read(sessionProvider.notifier).retry(),
          onSignOut: () => ref.read(sessionProvider.notifier).signOut(),
        );
      case SessionStatus.signedOut:
        return const SignInScreen();
      case SessionStatus.signedIn:
        if (session.confirmEmailPrompt) return const ConfirmEmailScreen(afterRegister: true);
        return const _SignedIn();
    }
  }
}

class _SignedIn extends ConsumerStatefulWidget {
  const _SignedIn();

  @override
  ConsumerState<_SignedIn> createState() => _SignedInState();
}

class _SignedInState extends ConsumerState<_SignedIn> {
  @override
  void initState() {
    super.initState();
    // Back to the invitation that asked to sign in first.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      final token = ref.read(pendingInvitationProvider.notifier).take();
      if (token == null) return;
      Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => AcceptInvitationScreen(initialToken: token)));
    });
  }

  @override
  Widget build(BuildContext context) {
    final workspaces = ref.watch(workspacesProvider);
    if (workspaces.hasValue) {
      if (workspaces.requireValue.isNotEmpty) return const ShellScreen();
      // A new account has no workspace: it creates its first one (or joins one by invitation).
      return ref.watch(featuresProvider).welcome?.call(context) ?? const CreateWorkspaceScreen(first: true);
    }
    if (workspaces.hasError) {
      return _Unreachable(
        error: workspaces.error,
        onRetry: () => ref.invalidate(workspacesLoaderProvider),
        onSignOut: () => ref.read(sessionProvider.notifier).signOut(),
      );
    }
    return const _Splash();
  }
}

/// The app's mark and name while the session is restored.
class _Splash extends StatelessWidget {
  const _Splash();

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const AppMark(size: 72),
            const SizedBox(height: AppSpacing.lg),
            Text(context.t('app.name'), style: AppText.pageTitle),
            const SizedBox(height: AppSpacing.sm),
            Text(context.t('common.loading'), style: AppText.caption),
          ],
        ),
      ),
    );
  }
}

/// The API cannot be reached and there is nothing to show from before.
class _Unreachable extends StatelessWidget {
  const _Unreachable({required this.onRetry, required this.onSignOut, this.error});

  final Object? error;
  final VoidCallback onRetry;
  final VoidCallback onSignOut;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsetsDirectional.all(AppSpacing.gutter),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const AppMark(),
              const SizedBox(height: AppSpacing.lg),
              ErrorState(
                message: error == null ? context.t('error.network') : failureMessage(context.strings, error!),
                onRetry: onRetry,
              ),
              AppButton(
                label: context.t('auth.sign_out'),
                kind: AppButtonKind.text,
                expand: false,
                onPressed: onSignOut,
              ),
            ],
          ),
        ),
      ),
    );
  }
}
