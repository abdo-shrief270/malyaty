import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import 'data/settings_api.dart';
import 'data/settings_models.dart';
import 'module_names.dart';

/// The roles of the workspace (`GET /roles`): the four system roles, then the workspace's own. With
/// `tenancy.manage` the member can create, edit and delete custom roles.
class RolesScreen extends ConsumerWidget {
  const RolesScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final roles = ref.watch(rolesProvider);
    final canManage = ref.watch(canProvider('tenancy.manage'));
    void open(Role? role) => Navigator.of(context).push(
      MaterialPageRoute<void>(builder: (_) => RoleEditorScreen(role: role)),
    );

    return AppPage(
      title: context.t('roles.title'),
      onRefresh: () async => ref.invalidate(rolesProvider),
      bottom: canManage
          ? AppButton(
              key: const Key('roles-new'),
              label: context.t('roles.new'),
              icon: LucideIcons.plus,
              onPressed: () => open(null),
            )
          : null,
      children: [
        Text(context.t('roles.intro'), style: AppText.caption),
        const SectionGap(),
        AsyncBody<List<Role>>(
          value: roles,
          onRetry: () => ref.invalidate(rolesProvider),
          builder: (context, list) {
            if (list.isEmpty) return EmptyState(message: context.t('roles.empty'));
            return AppListCard(
              children: [
                for (final role in list)
                  AppListRow(
                    key: ValueKey('role-${role.key}'),
                    title: role.name,
                    caption: context.t('roles.permission_count', {'count': role.permissions.length}),
                    status: role.isSystem ? context.t('roles.system') : null,
                    statusColor: AppColors.muted,
                    chevron: true,
                    onTap: () => open(role),
                  ),
              ],
            );
          },
        ),
      ],
    );
  }
}

/// One role: its name and its permissions, grouped by module, from `GET /permissions`. A system role, or any role
/// for a member without `tenancy.manage`, is shown read-only. [role] is null for a new role.
class RoleEditorScreen extends ConsumerStatefulWidget {
  const RoleEditorScreen({super.key, this.role});

  final Role? role;

  @override
  ConsumerState<RoleEditorScreen> createState() => _RoleEditorScreenState();
}

class _RoleEditorScreenState extends ConsumerState<RoleEditorScreen> {
  late final _name = TextEditingController(text: widget.role?.name ?? '');
  late final Set<String> _selected = {...?widget.role?.permissions};
  bool _busy = false;
  Object? _error;

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    final name = _name.text.trim();
    if (name.isEmpty) {
      setState(() => _error = localValidation({'name': context.t('validation.required')}));
      return;
    }
    await _run(() async {
      final api = ref.read(settingsApiProvider);
      final permissions = _selected.toList()..sort();
      if (widget.role == null) {
        await api.createRole(name: name, permissions: permissions);
      } else {
        await api.updateRole(widget.role!.id, name: name, permissions: permissions);
      }
    }, context.t('roles.saved'));
  }

  Future<void> _delete() async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('roles.delete'),
      message: context.t('roles.delete_confirm', {'name': widget.role!.name}),
      confirmLabel: context.t('roles.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    await _run(() => ref.read(settingsApiProvider).deleteRole(widget.role!.id), context.t('roles.deleted'));
  }

  Future<void> _run(Future<void> Function() action, String done) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await action();
      if (!mounted) return;
      ref.invalidate(rolesProvider);
      // The member's own role may be the one that changed.
      ref.invalidate(capabilitiesLoaderProvider);
      showAppMessage(context, done);
      Navigator.of(context).pop();
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  String _errorText(BuildContext context, Object error) {
    if (error is ApiFailure && error.code == 'role_in_use') return context.t('roles.in_use');
    if (error is ForbiddenFailure && error.code == 'cannot_grant_more') {
      // Name the missing rights in words rather than as keys.
      return context.t('error.cannot_grant_more', {
        'permissions': error.missingPermissions
            .map((key) => permissionName(context.strings, key))
            .join(context.t('common.list_separator')),
      });
    }
    return failureMessage(context.strings, error);
  }

  @override
  Widget build(BuildContext context) {
    final role = widget.role;
    final editable = ref.watch(canProvider('tenancy.manage')) && !(role?.isSystem ?? false);
    final permissions = ref.watch(permissionsProvider);
    final error = _error;
    final nameError = fieldError(error, 'name');

    return AppPage(
      title: role == null ? context.t('roles.new') : role.name,
      bottom: editable
          ? AppButton(key: const Key('role-save'), label: context.t('common.save'), loading: _busy, onPressed: _save)
          : null,
      children: [
        if (!editable)
          NoticeCard(
            icon: LucideIcons.lock,
            message: context.t(role?.isSystem ?? false ? 'roles.system_fixed' : 'roles.read_only'),
          )
        else
          AppTextField(
            key: const Key('role-name'),
            controller: _name,
            label: context.t('roles.name'),
            error: nameError,
            maxLength: 100,
          ),
        if (error != null && nameError == null)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
            child: Text(
              _errorText(context, error),
              key: const Key('form-error'),
              style: AppText.body.copyWith(color: AppColors.danger),
            ),
          ),
        const SectionGap(),
        SectionTitle(title: context.t('roles.permissions')),
        const SizedBox(height: AppSpacing.sm),
        AsyncBody<List<PermissionInfo>>(
          value: permissions,
          onRetry: () => ref.invalidate(permissionsProvider),
          builder: (context, all) {
            final modules = <String, List<PermissionInfo>>{};
            for (final permission in all) {
              modules.putIfAbsent(permission.module, () => []).add(permission);
            }
            if (modules.isEmpty) return EmptyState(message: context.t('roles.no_permissions'));
            return Column(
              children: [
                for (final entry in modules.entries) ...[
                  AppListCard(
                    children: [
                      AppListRow(title: moduleName(context.strings, entry.key)),
                      for (final permission in entry.value)
                        _PermissionRow(
                          permission: permission,
                          selected: _selected.contains(permission.key),
                          // An owner-only right cannot be put in a custom role.
                          onChanged: editable && !permission.ownerOnly
                              ? (value) => setState(
                                  () => value ? _selected.add(permission.key) : _selected.remove(permission.key),
                                )
                              : null,
                        ),
                    ],
                  ),
                  const SizedBox(height: AppSpacing.md),
                ],
              ],
            );
          },
        ),
        if (editable && role != null) ...[
          const SectionGap(),
          AppButton(
            key: const Key('role-delete'),
            label: context.t('roles.delete'),
            kind: AppButtonKind.danger,
            icon: LucideIcons.trash2,
            onPressed: _busy ? null : _delete,
          ),
        ],
      ],
    );
  }
}

class _PermissionRow extends StatelessWidget {
  const _PermissionRow({required this.permission, required this.selected, required this.onChanged});

  final PermissionInfo permission;
  final bool selected;
  final ValueChanged<bool>? onChanged;

  @override
  Widget build(BuildContext context) {
    return MergeSemantics(
      child: InkWell(
        key: ValueKey('permission-${permission.key}'),
        onTap: onChanged == null ? null : () => onChanged!(!selected),
        child: Padding(
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.xs),
          child: Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(actionName(context.strings, permission.action), style: AppText.body),
                    if (permission.ownerOnly) Text(context.t('roles.owner_only'), style: AppText.caption),
                  ],
                ),
              ),
              Checkbox(value: selected, onChanged: onChanged == null ? null : (value) => onChanged!(value ?? false)),
            ],
          ),
        ),
      ),
    );
  }
}
