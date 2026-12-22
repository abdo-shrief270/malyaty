import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';

/// The countries offered in the picker, each with its IANA timezone: Egypt and the wider region the product is for.
/// A workspace with another country keeps it and shows its code; the API has the last word on what is valid.
const _countries = <String, String>{
  'EG': 'Africa/Cairo',
  'SA': 'Asia/Riyadh',
  'AE': 'Asia/Dubai',
  'KW': 'Asia/Kuwait',
  'QA': 'Asia/Qatar',
  'BH': 'Asia/Bahrain',
  'OM': 'Asia/Muscat',
  'JO': 'Asia/Amman',
  'PS': 'Asia/Hebron',
  'LB': 'Asia/Beirut',
  'SY': 'Asia/Damascus',
  'IQ': 'Asia/Baghdad',
  'YE': 'Asia/Aden',
  'SD': 'Africa/Khartoum',
  'LY': 'Africa/Tripoli',
  'TN': 'Africa/Tunis',
  'DZ': 'Africa/Algiers',
  'MA': 'Africa/Casablanca',
  'MR': 'Africa/Nouakchott',
  'TR': 'Europe/Istanbul',
};

/// The settings of the current workspace: name, country, timezone and language (`PATCH /workspaces/{id}`, for members
/// with `tenancy.manage`; read-only for the rest), and closing it (`DELETE /workspaces/{id}`, for `tenancy.delete`).
/// Its kind and base currency are shown and never change.
class WorkspaceSettingsScreen extends ConsumerStatefulWidget {
  const WorkspaceSettingsScreen({super.key});

  @override
  ConsumerState<WorkspaceSettingsScreen> createState() => _WorkspaceSettingsScreenState();
}

class _WorkspaceSettingsScreenState extends ConsumerState<WorkspaceSettingsScreen> {
  late final Workspace? _initial = ref.read(currentWorkspaceProvider);
  late final _name = TextEditingController(text: _initial?.name ?? '');
  late String _country = _initial?.country ?? '';
  late String _timezone = _initial?.timezone ?? '';
  late String _locale = _initial?.locale ?? 'ar';
  bool _saving = false;
  Object? _error;

  static const _fields = ['name', 'country', 'timezone', 'locale'];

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
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await ref
          .read(workspacesLoaderProvider.notifier)
          .save(_initial!.id, name: name, country: _country, timezone: _timezone, locale: _locale);
      if (mounted) showAppMessage(context, context.t('common.saved'));
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  String _countryName(String code) => context.strings.maybe('country.$code') ?? code;

  Future<void> _pick({
    required String title,
    required String current,
    required Map<String, String> choices,
    required ValueChanged<String> onPicked,
  }) async {
    final picked = await showAppSheet<String>(
      context,
      title: title,
      builder: (sheetContext) => AppListCard(
        children: [
          for (final choice in {if (!choices.containsKey(current)) current: current, ...choices}.entries)
            AppListRow(
              key: ValueKey('choice-${choice.key}'),
              title: choice.value,
              trailing: choice.key == current
                  ? Semantics(
                      label: sheetContext.t('common.selected'),
                      child: const Icon(LucideIcons.check, color: AppColors.primary),
                    )
                  : null,
              onTap: () => Navigator.of(sheetContext).pop(choice.key),
            ),
        ],
      ),
    );
    if (picked != null && mounted) setState(() => onPicked(picked));
  }

  @override
  Widget build(BuildContext context) {
    final workspace = _initial;
    final canManage = ref.watch(canProvider('tenancy.manage'));
    final canDelete = ref.watch(canProvider('tenancy.delete'));
    if (workspace == null) {
      return AppPage(
        title: context.t('workspace.settings'),
        children: [EmptyState(message: context.t('workspace.none'))],
      );
    }

    Widget choiceRow(String field, String title, String value, VoidCallback onTap) {
      return AppListRow(
        key: Key('workspace-$field'),
        title: title,
        caption: value,
        status: fieldError(_error, field),
        statusColor: AppColors.danger,
        chevron: canManage,
        onTap: canManage ? onTap : null,
      );
    }

    return AppPage(
      title: context.t('workspace.settings'),
      bottom: canManage
          ? AppButton(
              key: const Key('workspace-save'),
              label: context.t('common.save'),
              loading: _saving,
              onPressed: _save,
            )
          : null,
      children: [
        if (!canManage) ...[
          NoticeCard(icon: LucideIcons.lock, message: context.t('workspace.read_only')),
          const SectionGap(),
        ],
        AppTextField(
          key: const Key('workspace-name'),
          controller: _name,
          label: context.t('workspace.name'),
          error: fieldError(_error, 'name'),
          enabled: canManage,
          maxLength: 100,
        ),
        FormError(_error, fields: _fields),
        const SectionGap(),
        AppListCard(
          children: [
            choiceRow(
              'country',
              context.t('workspace.country'),
              _countryName(_country),
              () => _pick(
                title: context.t('workspace.country'),
                current: _country,
                choices: {for (final code in _countries.keys) code: _countryName(code)},
                onPicked: (value) => _country = value,
              ),
            ),
            choiceRow(
              'timezone',
              context.t('workspace.timezone'),
              _timezone,
              () => _pick(
                title: context.t('workspace.timezone'),
                current: _timezone,
                choices: {for (final zone in _countries.values) zone: zone},
                onPicked: (value) => _timezone = value,
              ),
            ),
            choiceRow(
              'locale',
              context.t('workspace.language'),
              context.t('language.$_locale'),
              () => _pick(
                title: context.t('workspace.language'),
                current: _locale,
                choices: {
                  for (final code in const ['ar', 'en']) code: AppStrings(Locale(code)).t('language.$code'),
                },
                onPicked: (value) => _locale = value,
              ),
            ),
          ],
        ),
        const SectionGap(),
        AppListCard(
          children: [
            AppListRow(
              title: context.t('workspace.type_label'),
              caption: context.t('workspace.type.${workspace.type}'),
            ),
            AppListRow(title: context.t('workspace.base_currency'), caption: workspace.baseCurrency),
          ],
        ),
        if (canDelete) ...[
          const SectionGap(factor: 2),
          Text(context.t('workspace.delete_help'), style: AppText.caption),
          const SizedBox(height: AppSpacing.sm),
          AppButton(
            key: const Key('workspace-delete'),
            label: context.t('workspace.delete'),
            kind: AppButtonKind.danger,
            icon: LucideIcons.trash2,
            onPressed: _saving
                ? null
                : () => showAppSheet<void>(
                    context,
                    title: context.t('workspace.delete_title', {'name': workspace.name}),
                    builder: (_) => _DeleteForm(workspace: workspace),
                  ),
          ),
        ],
      ],
    );
  }
}

/// Closing asks for the workspace's name, and for a user with two-factor authentication for a fresh code when the API
/// wants one (`403 two_factor_required`): `POST /auth/2fa/challenge` without a challenge, then the same call again.
class _DeleteForm extends ConsumerStatefulWidget {
  const _DeleteForm({required this.workspace});

  final Workspace workspace;

  @override
  ConsumerState<_DeleteForm> createState() => _DeleteFormState();
}

class _DeleteFormState extends ConsumerState<_DeleteForm> {
  final _name = TextEditingController();
  final _code = TextEditingController();
  bool _needsCode = false;
  bool _busy = false;
  Object? _error;

  @override
  void dispose() {
    _name.dispose();
    _code.dispose();
    super.dispose();
  }

  Future<void> _delete() async {
    final local = <String, String>{
      if (_name.text.trim() != widget.workspace.name) 'name': context.t('workspace.delete_name_wrong'),
      if (_needsCode && _code.text.trim().isEmpty) 'code': context.t('validation.required'),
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
      if (_needsCode) await ref.read(authApiProvider).answerChallenge(code: _code.text.trim());
      await ref.read(workspacesLoaderProvider.notifier).delete(widget.workspace.id);
      if (!mounted) return;
      final message = context.t('workspace.deleted');
      final messenger = ScaffoldMessenger.of(context);
      Navigator.of(context).popUntil((route) => route.isFirst);
      messenger.showSnackBar(SnackBar(content: Text(message)));
    } on ApiFailure catch (failure) {
      if (!mounted) return;
      setState(() {
        _error = failure;
        if (failure.code == 'two_factor_required') _needsCode = true;
      });
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(context.t('workspace.delete_confirm'), style: AppText.body),
        const SizedBox(height: AppSpacing.lg),
        AppTextField(
          key: const Key('workspace-delete-name'),
          controller: _name,
          label: context.t('workspace.delete_name'),
          hint: widget.workspace.name,
          error: fieldError(_error, 'name'),
        ),
        if (_needsCode) ...[
          const SizedBox(height: AppSpacing.lg),
          AppTextField(
            key: const Key('workspace-delete-code'),
            controller: _code,
            label: context.t('auth.code'),
            error: fieldError(_error, 'code'),
            keyboardType: TextInputType.number,
            inputFormatters: [FilteringTextInputFormatter.digitsOnly],
            autofillHints: const [AutofillHints.oneTimeCode],
            maxLength: 6,
            leftToRight: true,
          ),
        ],
        FormError(_error, fields: const ['name', 'code']),
        const SizedBox(height: AppSpacing.xl),
        AppButton(
          key: const Key('workspace-delete-confirm'),
          label: context.t('workspace.delete'),
          kind: AppButtonKind.danger,
          loading: _busy,
          onPressed: _delete,
        ),
      ],
    );
  }
}
