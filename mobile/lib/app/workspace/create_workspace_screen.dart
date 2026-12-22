import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import '../settings/accept_invitation_screen.dart';

/// Creates a workspace (`POST /workspaces`): its kind and its name. The caller becomes the owner and the app
/// switches to it. The currency, country and time zone take the user's defaults; onboarding (WP-601) asks for more.
///
/// With [first] it is the screen a new user lands on, with no way back but signing out.
class CreateWorkspaceScreen extends ConsumerStatefulWidget {
  const CreateWorkspaceScreen({super.key, this.first = false});

  final bool first;

  @override
  ConsumerState<CreateWorkspaceScreen> createState() => _CreateWorkspaceScreenState();
}

class _CreateWorkspaceScreenState extends ConsumerState<CreateWorkspaceScreen> {
  final _name = TextEditingController();
  String _type = 'personal';
  bool _saving = false;
  Object? _error;

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Future<void> _create() async {
    final name = _name.text.trim();
    if (name.isEmpty) {
      setState(
        () => _error = ValidationFailure(
          fields: {
            'name': [context.t('validation.required')],
          },
        ),
      );
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await ref.read(workspacesLoaderProvider.notifier).create(type: _type, name: name);
      if (!mounted) return;
      if (!widget.first) Navigator.of(context).pop();
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final error = _error;
    final fieldError = error is ValidationFailure ? error.first('name') : null;
    return AppPage(
      title: context.t(widget.first ? 'workspace.first_title' : 'workspace.new'),
      bottom: AppButton(
        key: const Key('workspace-create'),
        label: context.t('workspace.create'),
        loading: _saving,
        onPressed: _create,
      ),
      children: [
        if (widget.first) ...[
          Text(context.t('workspace.first_intro'), style: AppText.body.copyWith(color: AppColors.muted)),
          const SectionGap(),
        ],
        Text(context.t('workspace.type_label'), style: AppText.sectionTitle),
        const SizedBox(height: AppSpacing.sm),
        AppListCard(
          children: [
            for (final type in const ['personal', 'business'])
              AppListRow(
                key: ValueKey('workspace-type-$type'),
                leading: Icon(type == 'personal' ? LucideIcons.user : LucideIcons.building2),
                title: context.t('workspace.type.$type'),
                caption: context.t('workspace.type.${type}_help'),
                trailing: Semantics(
                  selected: _type == type,
                  child: Icon(
                    _type == type ? LucideIcons.circleCheck : LucideIcons.circle,
                    color: _type == type ? AppColors.primary : AppColors.muted,
                  ),
                ),
                onTap: () => setState(() => _type = type),
              ),
          ],
        ),
        const SectionGap(),
        AppTextField(
          key: const Key('workspace-name'),
          controller: _name,
          label: context.t('workspace.name'),
          hint: context.t(_type == 'personal' ? 'workspace.name_hint_personal' : 'workspace.name_hint_business'),
          error: fieldError,
          maxLength: 100,
          textInputAction: TextInputAction.done,
          onSubmitted: (_) => _create(),
        ),
        if (error != null && fieldError == null) ...[
          const SizedBox(height: AppSpacing.md),
          Text(failureMessage(context.strings, error), style: AppText.body.copyWith(color: AppColors.danger)),
        ],
        if (widget.first) ...[
          const SectionGap(factor: 2),
          AppButton(
            label: context.t('invite.have_one'),
            kind: AppButtonKind.text,
            onPressed: () =>
                Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const AcceptInvitationScreen())),
          ),
          AppButton(
            label: context.t('auth.sign_out'),
            kind: AppButtonKind.text,
            onPressed: () => ref.read(sessionProvider.notifier).signOut(),
          ),
        ],
      ],
    );
  }
}
