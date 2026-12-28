import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import '../auth/confirm_email_screen.dart';
import 'data/settings_api.dart';
import 'data/settings_models.dart';

/// The token of an invitation from what the user has: the whole link from the email
/// (`https://…/invites/<token>`), a path, or the token alone. Null when nothing usable is in [input]; never throws.
String? invitationTokenFrom(String? input) {
  final text = input?.trim() ?? '';
  if (text.isEmpty) return null;
  final match = RegExp(r'/invites/([^/?#\s]+)').firstMatch(text);
  // A token is letters and digits. Anything else in its place is a damaged link (`/invites/%zz`), which is not decoded.
  if (match != null) return RegExp(r'^[\w.~-]+$').hasMatch(match.group(1)!) ? match.group(1) : null;
  // A bare token has no slashes and no spaces.
  return text.contains('/') || text.contains(RegExp(r'\s')) ? null : text;
}

/// An invitation the user opened while signed out. After signing in, the app returns to it.
class PendingInvitation extends Notifier<String?> {
  @override
  String? build() => null;

  void set(String? token) => state = token;

  /// The token, handed out once.
  String? take() {
    final token = state;
    if (token != null) state = null;
    return token;
  }
}

final pendingInvitationProvider = NotifierProvider<PendingInvitation, String?>(PendingInvitation.new);

/// Accept an invitation by its link or token: `GET /invites/{token}` shows who invites to what (open to guests),
/// `POST /invites/{token}/accept` joins. Joining needs a signed-in user whose confirmed email is the invited
/// address; `403 email_not_verified` and `403 invite_email_mismatch` are explained with what to do next.
class AcceptInvitationScreen extends ConsumerStatefulWidget {
  const AcceptInvitationScreen({super.key, this.initialToken});

  /// The token of a link that opened the app.
  final String? initialToken;

  @override
  ConsumerState<AcceptInvitationScreen> createState() => _AcceptInvitationScreenState();
}

class _AcceptInvitationScreenState extends ConsumerState<AcceptInvitationScreen> {
  final _input = TextEditingController();
  String? _token;
  Invitation? _invitation;
  bool _busy = false;
  Object? _error;

  @override
  void initState() {
    super.initState();
    final token = widget.initialToken;
    if (token != null) {
      _input.text = token;
      WidgetsBinding.instance.addPostFrameCallback((_) => _lookUp());
    }
  }

  @override
  void dispose() {
    _input.dispose();
    super.dispose();
  }

  Future<void> _lookUp() async {
    final token = invitationTokenFrom(_input.text);
    if (token == null) {
      setState(() => _error = localValidation({'token': context.t('invite.token_invalid')}));
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final invitation = await ref.read(settingsApiProvider).invitation(token);
      if (!mounted) return;
      setState(() {
        _token = token;
        _invitation = invitation;
      });
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _accept() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final workspace = await ref.read(settingsApiProvider).acceptInvitation(_token!);
      if (!mounted) return;
      final message = context.t('invite.joined', {'workspace': workspace.name});
      final messenger = ScaffoldMessenger.of(context);
      // The new workspace joins the list and becomes the current one.
      ref.read(workspacesLoaderProvider.notifier).add(workspace);
      ref.invalidate(workspacesLoaderProvider);
      Navigator.of(context).popUntil((route) => route.isFirst);
      messenger.showSnackBar(SnackBar(content: Text(message)));
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  void _signInFirst() {
    ref.read(pendingInvitationProvider.notifier).set(_token);
    Navigator.of(context).popUntil((route) => route.isFirst);
  }

  String _errorText(BuildContext context, Object error) {
    if (error is NotFoundFailure || (error is ApiFailure && error.code == 'invite_invalid')) {
      return context.t('invite.invalid');
    }
    if (error is ApiFailure && error.code == 'already_member') return context.t('invite.already_member');
    return failureMessage(context.strings, error);
  }

  @override
  Widget build(BuildContext context) {
    final invitation = _invitation;
    return AppPage(
      title: context.t('invite.title'),
      children: invitation == null ? _tokenStep(context) : _invitationStep(context, invitation),
    );
  }

  List<Widget> _tokenStep(BuildContext context) {
    final error = _error;
    final tokenError = fieldError(error, 'token');
    return [
      Text(context.t('invite.intro'), style: AppText.body),
      const SectionGap(),
      AppTextField(
        key: const Key('invite-token'),
        controller: _input,
        label: context.t('invite.token'),
        error: tokenError,
        leftToRight: true,
        textInputAction: TextInputAction.done,
        onSubmitted: (_) => _lookUp(),
      ),
      if (error != null && tokenError == null)
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
          child: Text(
            _errorText(context, error),
            key: const Key('form-error'),
            style: AppText.body.copyWith(color: AppColors.danger),
          ),
        ),
      const SizedBox(height: AppSpacing.xl),
      AppButton(
        key: const Key('invite-look-up'),
        label: context.t('invite.look_up'),
        loading: _busy,
        onPressed: _lookUp,
      ),
    ];
  }

  List<Widget> _invitationStep(BuildContext context, Invitation invitation) {
    final user = ref.watch(currentUserProvider);
    final error = _error;
    final notVerified = error is ApiFailure && error.code == 'email_not_verified';
    final mismatch = error is ApiFailure && error.code == 'invite_email_mismatch';
    return [
      AppCard(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              invitation.invitedBy == null
                  ? context.t('invite.to', {'workspace': invitation.workspaceName})
                  : context.t('invite.by_to', {'name': invitation.invitedBy, 'workspace': invitation.workspaceName}),
              key: const Key('invite-summary'),
              style: AppText.rowTitle,
            ),
            const SizedBox(height: AppSpacing.xs),
            Text(
              context.t('invite.details', {
                'type': context.t('workspace.type.${invitation.workspaceType}'),
                'role': invitation.roleName,
              }),
              style: AppText.caption,
            ),
            if (invitation.invitedEmail != null)
              Text(context.t('invite.sent_to', {'email': invitation.invitedEmail}), style: AppText.caption),
            if (invitation.expiresAt != null)
              Text(
                context.t('invite.expires', {'date': formatDay(context.strings, invitation.expiresAt!.toLocal())}),
                style: AppText.caption,
              ),
          ],
        ),
      ),
      if (error != null) ...[
        const SectionGap(),
        if (notVerified)
          NoticeCard(
            key: const Key('invite-not-verified'),
            icon: LucideIcons.mail,
            message: context.t('error.email_not_verified'),
            actionLabel: context.t('home.confirm_email_action'),
            onAction: () =>
                Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const ConfirmEmailScreen())),
          )
        else if (mismatch)
          NoticeCard(
            key: const Key('invite-mismatch'),
            icon: LucideIcons.circleAlert,
            message: context.t('invite.mismatch', {
              'invited': invitation.invitedEmail ?? '',
              'email': user?.email ?? '',
            }),
          )
        else
          Text(
            _errorText(context, error),
            key: const Key('form-error'),
            style: AppText.body.copyWith(color: AppColors.danger),
          ),
      ],
      const SectionGap(factor: 1.5),
      if (user == null)
        AppButton(key: const Key('invite-sign-in'), label: context.t('invite.sign_in_first'), onPressed: _signInFirst)
      else
        AppButton(
          key: const Key('invite-accept'),
          label: context.t('invite.accept'),
          loading: _busy,
          onPressed: _accept,
        ),
      const SizedBox(height: AppSpacing.sm),
      AppButton(
        label: context.t('invite.other'),
        kind: AppButtonKind.text,
        onPressed: () => setState(() {
          _invitation = null;
          _token = null;
          _error = null;
        }),
      ),
    ];
  }
}
