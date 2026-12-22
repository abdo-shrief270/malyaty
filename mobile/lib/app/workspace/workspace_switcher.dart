import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import '../settings/accept_invitation_screen.dart';
import 'create_workspace_screen.dart';

/// The workspace switcher: the list of `GET /me/workspaces`, creating a workspace, and joining one by invitation.
/// Picking a workspace is remembered on the phone; the capabilities are fetched again for it.
Future<void> showWorkspaceSwitcher(BuildContext context) {
  return showAppSheet<void>(
    context,
    title: context.t('workspace.switch'),
    builder: (_) => const _WorkspaceSwitcher(),
  );
}

class _WorkspaceSwitcher extends ConsumerWidget {
  const _WorkspaceSwitcher();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final workspaces = ref.watch(workspacesProvider);
    final currentId = ref.watch(currentWorkspaceIdProvider);
    // The sheet closes first, then the screen opens on the page under it.
    void leaveTo(Widget screen) {
      final navigator = Navigator.of(context);
      navigator.pop();
      navigator.push(MaterialPageRoute<void>(builder: (_) => screen));
    }

    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AsyncBody<List<Workspace>>(
          value: workspaces,
          onRetry: () => ref.invalidate(workspacesProvider),
          loading: const LoadingBlocks(rows: 2),
          builder: (context, list) => list.isEmpty
              ? EmptyState(message: context.t('workspace.empty'))
              : AppListCard(
                  children: [
                    for (final workspace in list)
                      AppListRow(
                        key: ValueKey('workspace-${workspace.id}'),
                        title: workspace.name,
                        caption: context.t('workspace.caption', {
                          'type': context.t('workspace.type.${workspace.type}'),
                          'role': workspace.role.name,
                        }),
                        trailing: workspace.id == currentId
                            ? Semantics(
                                label: context.t('workspace.current'),
                                child: const Icon(LucideIcons.check, color: AppColors.primary),
                              )
                            : null,
                        onTap: () {
                          ref.read(selectedWorkspaceIdProvider.notifier).set(workspace.id);
                          Navigator.of(context).pop();
                        },
                      ),
                  ],
                ),
        ),
        const SizedBox(height: AppSpacing.lg),
        AppButton(
          key: const Key('workspace-new'),
          label: context.t('workspace.new'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.plus,
          onPressed: () => leaveTo(const CreateWorkspaceScreen()),
        ),
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          label: context.t('invite.title'),
          kind: AppButtonKind.text,
          icon: LucideIcons.mailCheck,
          onPressed: () => leaveTo(const AcceptInvitationScreen()),
        ),
      ],
    );
  }
}
