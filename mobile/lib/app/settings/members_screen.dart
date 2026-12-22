import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import 'data/settings_api.dart';
import 'data/settings_models.dart';

/// Members and open invitations of the workspace (`GET /members`). With `tenancy.manage` the member can invite,
/// change a role, suspend, restore and remove; everyone can leave but the owner, who hands the workspace over first. The API refuses to hand out more than the caller
/// holds (`403 cannot_grant_more`); the message names what is missing.
class MembersScreen extends ConsumerWidget {
  const MembersScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final members = ref.watch(membersProvider);
    final canManage = ref.watch(canProvider('tenancy.manage'));
    // Only what the API can say yes to: nobody changes the owner, and oneself one can only take out.
    bool hasActions(Member member) => member.isMe || (canManage && !member.isOwner);

    return AppPage(
      title: context.t('members.title'),
      onRefresh: () async => ref.invalidate(membersProvider),
      bottom: canManage
          ? AppButton(
              key: const Key('members-invite'),
              label: context.t('members.invite'),
              icon: LucideIcons.userPlus,
              onPressed: () =>
                  showAppSheet<void>(context, title: context.t('members.invite'), builder: (_) => const _InviteForm()),
            )
          : null,
      children: [
        AsyncBody<List<Member>>(
          value: members,
          onRetry: () => ref.invalidate(membersProvider),
          builder: (context, list) {
            if (list.isEmpty) return EmptyState(message: context.t('members.empty'));
            return AppListCard(
              children: [
                for (final member in list)
                  AppListRow(
                    key: ValueKey('member-${member.id}'),
                    leading: InitialsAvatar(name: member.displayName),
                    title: member.isMe ? context.t('members.you', {'name': member.displayName}) : member.displayName,
                    caption: member.isInvitation ? member.role.name : '${member.role.name} · ${member.email}',
                    status: switch (member.status) {
                      'invited' =>
                        member.inviteExpiresAt == null
                            ? context.t('members.status.invited')
                            : context.t('members.status.invited_until', {
                                'date': formatDay(context.strings, member.inviteExpiresAt!.toLocal()),
                              }),
                      'suspended' => context.t('members.status.suspended'),
                      _ => null,
                    },
                    chevron: hasActions(member),
                    // Without the right to manage, the only thing a member can do here is leave.
                    onTap: hasActions(member)
                        ? () => showAppSheet<void>(
                            context,
                            title: member.displayName,
                            builder: (_) => _MemberActions(member: member, canManage: canManage),
                          )
                        : null,
                  ),
              ],
            );
          },
        ),
      ],
    );
  }
}

/// What can be done with one member, as a sheet of buttons.
class _MemberActions extends ConsumerStatefulWidget {
  const _MemberActions({required this.member, required this.canManage});

  final Member member;
  final bool canManage;

  @override
  ConsumerState<_MemberActions> createState() => _MemberActionsState();
}

class _MemberActionsState extends ConsumerState<_MemberActions> {
  bool _busy = false;
  Object? _error;

  Member get _member => widget.member;

  /// Runs a write, then closes the sheet with [done] as the message. On a failure the sheet stays and says why.
  Future<void> _run(
    Future<void> Function(SettingsApi api) action,
    String done, {
    bool left = false,
    bool handedOver = false,
  }) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await action(ref.read(settingsApiProvider));
      if (!mounted) return;
      final messenger = ScaffoldMessenger.of(context);
      if (left) {
        // No longer a member: the workspace list changes and the app moves to another workspace.
        Navigator.of(context).popUntil((route) => route.isFirst);
        ref.invalidate(workspacesLoaderProvider);
      } else {
        Navigator.of(context).pop();
        ref.invalidate(membersProvider);
      }
      if (handedOver) {
        // The caller is an admin now: everything built from an owner's rights is stale.
        ref
          ..invalidate(workspacesLoaderProvider)
          ..invalidate(capabilitiesLoaderProvider);
      }
      messenger
        ..hideCurrentSnackBar()
        ..showSnackBar(SnackBar(content: Text(done)));
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _confirmed({
    required String title,
    required String message,
    required String confirmLabel,
    required Future<void> Function() then,
  }) async {
    final ok = await showAppConfirm(context, title: title, message: message, confirmLabel: confirmLabel, danger: true);
    if (ok && mounted) await then();
  }

  Future<void> _changeRole() async {
    final role = await showAppSheet<Role>(
      context,
      title: context.t('members.change_role'),
      builder: (_) => _RolePicker(selectedId: _member.role.id),
    );
    if (role == null || role.id == _member.role.id || !mounted) return;
    await _run((api) => api.updateMember(_member.id, roleId: role.id), context.t('members.role_changed'));
  }

  Future<void> _handOver() => _confirmed(
    title: context.t('members.hand_over_title', {'name': _member.displayName}),
    message: context.t('members.hand_over_confirm'),
    confirmLabel: context.t('members.hand_over'),
    then: () => _run(
      (api) => api.handOver(_member.id),
      context.t('members.handed_over', {'name': _member.displayName}),
      handedOver: true,
    ),
  );

  @override
  Widget build(BuildContext context) {
    final name = _member.displayName;
    // Handing the workspace over needs the right only its owner holds.
    final canHandOver = widget.canManage && ref.watch(canProvider('tenancy.delete'));
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text('${_member.role.name} · ${_member.email}', style: AppText.caption),
        FormError(_error),
        const SizedBox(height: AppSpacing.lg),
        if (_busy) const LinearProgressIndicator(),
        if (_member.isMe && _member.isOwner)
          Text(context.t('members.owner_leave_help'), key: const Key('member-owner-help'), style: AppText.body)
        else if (_member.isMe)
          AppButton(
            key: const Key('member-leave'),
            label: context.t('members.leave'),
            kind: AppButtonKind.danger,
            icon: LucideIcons.doorOpen,
            onPressed: _busy
                ? null
                : () => _confirmed(
                    title: context.t('members.leave'),
                    message: context.t('members.leave_confirm'),
                    confirmLabel: context.t('members.leave'),
                    then: () => _run((api) => api.removeMember(_member.id), context.t('members.left'), left: true),
                  ),
          )
        else if (widget.canManage && !_member.isOwner) ...[
          if (_member.isInvitation) ...[
            AppButton(
              key: const Key('member-resend'),
              label: context.t('members.resend'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.mail,
              onPressed: _busy
                  ? null
                  : () => _run(
                      (api) => api.invite(email: _member.email, roleId: _member.role.id),
                      context.t('members.invited', {'email': _member.email}),
                    ),
            ),
            const SizedBox(height: AppSpacing.sm),
            AppButton(
              key: const Key('member-withdraw'),
              label: context.t('members.withdraw'),
              kind: AppButtonKind.danger,
              onPressed: _busy
                  ? null
                  : () => _confirmed(
                      title: context.t('members.withdraw'),
                      message: context.t('members.withdraw_confirm', {'email': _member.email}),
                      confirmLabel: context.t('members.withdraw'),
                      then: () => _run((api) => api.removeMember(_member.id), context.t('members.withdrawn')),
                    ),
            ),
          ] else ...[
            AppButton(
              key: const Key('member-change-role'),
              label: context.t('members.change_role'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.shield,
              onPressed: _busy ? null : _changeRole,
            ),
            const SizedBox(height: AppSpacing.sm),
            if (_member.status == 'suspended')
              AppButton(
                key: const Key('member-restore'),
                label: context.t('members.restore'),
                kind: AppButtonKind.secondary,
                onPressed: _busy
                    ? null
                    : () => _run(
                        (api) => api.updateMember(_member.id, status: 'active'),
                        context.t('members.restored', {'name': name}),
                      ),
              )
            else
              AppButton(
                key: const Key('member-suspend'),
                label: context.t('members.suspend'),
                kind: AppButtonKind.secondary,
                icon: LucideIcons.ban,
                onPressed: _busy
                    ? null
                    : () => _confirmed(
                        title: context.t('members.suspend'),
                        message: context.t('members.suspend_confirm', {'name': name}),
                        confirmLabel: context.t('members.suspend'),
                        then: () => _run(
                          (api) => api.updateMember(_member.id, status: 'suspended'),
                          context.t('members.suspended', {'name': name}),
                        ),
                      ),
              ),
            const SizedBox(height: AppSpacing.sm),
            AppButton(
              key: const Key('member-remove'),
              label: context.t('members.remove'),
              kind: AppButtonKind.danger,
              icon: LucideIcons.trash2,
              onPressed: _busy
                  ? null
                  : () => _confirmed(
                      title: context.t('members.remove'),
                      message: context.t('members.remove_confirm', {'name': name}),
                      confirmLabel: context.t('members.remove'),
                      then: () =>
                          _run((api) => api.removeMember(_member.id), context.t('members.removed', {'name': name})),
                    ),
            ),
            if (canHandOver && _member.status == 'active') ...[
              const SizedBox(height: AppSpacing.sm),
              AppButton(
                key: const Key('member-hand-over'),
                label: context.t('members.hand_over'),
                kind: AppButtonKind.text,
                icon: LucideIcons.keyRound,
                onPressed: _busy ? null : _handOver,
              ),
            ],
          ],
        ],
      ],
    );
  }
}

/// The system's owner role is not offered: it is never given by invitation (`422 role_not_assignable`), and giving
/// it to a member hands the whole workspace over, which is an action of its own with its own question.
bool _assignable(Role role) => !role.isOwner;

/// The roles of the workspace as a list to pick one from. Popping returns the role.
class _RolePicker extends ConsumerWidget {
  const _RolePicker({this.selectedId});

  final String? selectedId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return AsyncBody<List<Role>>(
      value: ref.watch(rolesProvider),
      onRetry: () => ref.invalidate(rolesProvider),
      builder: (context, roles) => AppListCard(
        children: [
          for (final role in roles.where(_assignable))
            AppListRow(
              key: ValueKey('role-option-${role.key}'),
              title: role.name,
              caption: context.t('roles.permission_count', {'count': role.permissions.length}),
              trailing: role.id == selectedId ? const Icon(LucideIcons.check, color: AppColors.primary) : null,
              onTap: () => Navigator.of(context).pop(role),
            ),
        ],
      ),
    );
  }
}

/// Invite an email address with a role (`POST /members/invite`).
class _InviteForm extends ConsumerStatefulWidget {
  const _InviteForm();

  @override
  ConsumerState<_InviteForm> createState() => _InviteFormState();
}

class _InviteFormState extends ConsumerState<_InviteForm> {
  final _email = TextEditingController();
  Role? _role;
  bool _busy = false;
  Object? _error;

  @override
  void dispose() {
    _email.dispose();
    super.dispose();
  }

  Future<void> _invite() async {
    final email = _email.text.trim();
    final local = <String, String>{
      if (email.isEmpty) 'email': context.t('validation.required'),
      if (_role == null) 'role_id': context.t('members.pick_role'),
    };
    if (local.isNotEmpty) {
      setState(() => _error = localValidation(local));
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(settingsApiProvider).invite(email: email, roleId: _role!.id);
      if (!mounted) return;
      final message = context.t('members.invited', {'email': email});
      final messenger = ScaffoldMessenger.of(context);
      Navigator.of(context).pop();
      ref.invalidate(membersProvider);
      messenger.showSnackBar(SnackBar(content: Text(message)));
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final roles = ref.watch(rolesProvider);
    final roleError = fieldError(_error, 'role_id');
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(context.t('members.invite_intro'), style: AppText.caption),
        const SizedBox(height: AppSpacing.lg),
        AppTextField(
          key: const Key('invite-email'),
          controller: _email,
          label: context.t('auth.email'),
          error: fieldError(_error, 'email'),
          keyboardType: TextInputType.emailAddress,
          leftToRight: true,
        ),
        const SizedBox(height: AppSpacing.lg),
        Text(
          context.t('members.role'),
          style: AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w600),
        ),
        const SizedBox(height: 6),
        AsyncBody<List<Role>>(
          value: roles,
          onRetry: () => ref.invalidate(rolesProvider),
          loading: const LoadingBlocks(rows: 2),
          builder: (context, list) => AppListCard(
            children: [
              for (final role in list.where(_assignable))
                AppListRow(
                  key: ValueKey('invite-role-${role.key}'),
                  title: role.name,
                  trailing: Semantics(
                    selected: _role?.id == role.id,
                    child: Icon(
                      _role?.id == role.id ? LucideIcons.circleCheck : LucideIcons.circle,
                      color: _role?.id == role.id ? AppColors.primary : AppColors.muted,
                    ),
                  ),
                  onTap: () => setState(() => _role = role),
                ),
            ],
          ),
        ),
        if (roleError != null)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: 6, start: AppSpacing.xs),
            child: Text(roleError, style: AppText.caption.copyWith(color: AppColors.danger)),
          ),
        FormError(_error, fields: const ['email', 'role_id']),
        const SizedBox(height: AppSpacing.xl),
        AppButton(
          key: const Key('invite-submit'),
          label: context.t('members.send_invite'),
          loading: _busy,
          onPressed: _invite,
        ),
      ],
    );
  }
}
