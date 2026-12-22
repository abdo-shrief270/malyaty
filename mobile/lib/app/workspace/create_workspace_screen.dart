import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/reference/regions.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import '../settings/accept_invitation_screen.dart';
import 'choice_screen.dart';

/// Creates a workspace (`POST /workspaces`): its kind, name, main currency, country and timezone. The caller becomes
/// the owner and the app switches to it. The last three start from where the phone is and are always shown: the main
/// currency can never change afterwards.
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

  // Until the phone has said where it is, and when it does not say: the product's home.
  String _country = 'EG';
  String _currency = 'EGP';
  String _timezone = 'Africa/Cairo';

  /// What the user chose with their own hands, which no guess replaces.
  final _chosen = <String>{};
  bool _saving = false;
  Object? _error;

  static const _fields = ['name', 'base_currency', 'country', 'timezone'];

  @override
  void initState() {
    super.initState();
    unawaited(_startWhereThePhoneIs());
  }

  Future<void> _startWhereThePhoneIs() async {
    final region = await ref.read(readDeviceRegionProvider)();
    if (!mounted) return;
    setState(() {
      if (!_chosen.contains('country')) _country = region.country ?? _country;
      if (!_chosen.contains('currency')) _currency = region.currency ?? _currency;
      if (!_chosen.contains('timezone')) _timezone = region.timezone ?? _timezone;
    });
  }

  Future<void> _pickCurrency() async {
    final picked = await pickChoice(
      context,
      title: context.t('workspace.base_currency'),
      current: _currency,
      choices: currencyChoices(context.strings, _currency),
    );
    if (picked == null || !mounted) return;
    setState(() {
      _currency = picked;
      _chosen.add('currency');
    });
  }

  /// Another country brings its own currency and timezone, unless the user chose those.
  Future<void> _pickCountry() async {
    final picked = await pickChoice(
      context,
      title: context.t('workspace.country'),
      current: _country,
      choices: countryChoices(context.strings, _country),
    );
    if (picked == null || !mounted) return;
    setState(() {
      _country = picked;
      _chosen.add('country');
      final region = regions[picked];
      if (region == null) return;
      if (!_chosen.contains('currency')) _currency = region.currency;
      if (!_chosen.contains('timezone') && !region.timezones.contains(_timezone)) _timezone = region.timezones.first;
    });
  }

  Future<void> _pickTimezone() async {
    final picked = await pickChoice(
      context,
      title: context.t('workspace.timezone'),
      current: _timezone,
      choices: timezoneChoices(context.strings, country: _country, current: _timezone),
    );
    if (picked == null || !mounted) return;
    setState(() {
      _timezone = picked;
      _chosen.add('timezone');
    });
  }

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Future<void> _create() async {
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
          .create(
            type: _type,
            name: name,
            baseCurrency: _currency,
            country: _country,
            timezone: _timezone,
            timezoneIsGuess: !_chosen.contains('timezone'),
          );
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
    AppListRow row(String field, String title, String value, String? help, VoidCallback onTap) => AppListRow(
      key: Key('workspace-$field'),
      title: title,
      caption: help == null ? value : '$value\n$help',
      status: fieldError(_error, field),
      statusColor: AppColors.danger,
      chevron: true,
      onTap: onTap,
    );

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
          error: fieldError(_error, 'name'),
          maxLength: 100,
          textInputAction: TextInputAction.done,
        ),
        const SectionGap(),
        AppListCard(
          children: [
            row(
              'base_currency',
              context.t('workspace.base_currency'),
              currencyName(context.strings, _currency),
              context.t('workspace.base_currency_help'),
              _pickCurrency,
            ),
            row('country', context.t('workspace.country'), countryName(context.strings, _country), null, _pickCountry),
            row(
              'timezone',
              context.t('workspace.timezone'),
              _timezone,
              context.t('workspace.timezone_help'),
              _pickTimezone,
            ),
          ],
        ),
        FormError(_error, fields: _fields),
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
