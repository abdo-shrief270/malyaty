import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show pickDay;
import '../../holdings/holdings_feature.dart' show WritingState, openOwned;
import '../../people_ledger/people_ledger_feature.dart' show QuietLine;
import '../../projects/projects_feature.dart' show Loaded, isolate;
import '../../transactions/transactions_feature.dart'
    show FilterChips, FilterChoice, Loading, OfflineNotice, PickRow, firstEntryDay, partError, todayOnPhone;
import '../domain/zakat.dart';
import 'parts.dart';
import 'zakat_providers.dart';

/// Opens what counts for somebody's own zakat, the first time and whenever they want to change it. It needs
/// `zakat.create`.
Future<void> changeZakat(BuildContext context) => openOwned<void>(context, const _ProfilePage());

/// Loads what is there, and then stays with it: a form does not change under somebody's hands.
class _ProfilePage extends ConsumerStatefulWidget {
  const _ProfilePage();

  @override
  ConsumerState<_ProfilePage> createState() => _ProfilePageState();
}

class _ProfilePageState extends ConsumerState<_ProfilePage> {
  ZakatProfile? _profile;

  @override
  Widget build(BuildContext context) {
    final loaded = ref.watch(zakatProfileProvider);
    if (loaded.value case final now? when !now.stale) _profile ??= now.value;
    final profile = _profile;
    if (profile != null) return _ProfileForm(profile);
    void retry() => ref.invalidate(zakatProfileLoaderProvider);
    return AppPage(
      title: context.t('zakat.change'),
      children: [
        Loading<Loaded<ZakatProfile>>(
          value: loaded,
          onRetry: retry,
          // Nothing is changed from an old answer.
          builder: (_, _) => OfflineNotice(onRetry: retry),
        ),
      ],
    );
  }
}

/// How their zakat is worked out: the day their year began, in the calendar they go by, what the least amount is measured by,
/// and what counts. Only what was changed is sent.
class _ProfileForm extends ConsumerStatefulWidget {
  const _ProfileForm(this.profile);

  final ZakatProfile profile;

  @override
  ConsumerState<_ProfileForm> createState() => _ProfileFormState();
}

class _ProfileFormState extends ConsumerState<_ProfileForm> with WritingState {
  late ZakatCalendar _calendar = widget.profile.calendar;
  late NisabBasis _basis = widget.profile.basis;
  late String? _start = widget.profile.start;
  late final Map<String, bool> _counts = {for (final choice in widget.profile.choices) choice.key: choice.counts};

  @override
  Map<String, String> get codes => zakatCodes;

  Map<String, Object?> get _changes =>
      widget.profile.changesTo(basis: _basis, calendar: _calendar, start: _start, counts: _counts);

  bool get _isChanged =>
      _calendar != widget.profile.calendar ||
      _basis != widget.profile.basis ||
      _start != widget.profile.start ||
      widget.profile.choices.any((choice) => _counts[choice.key] != choice.counts);

  void _save() {
    final changes = _changes;
    if (changes.isEmpty) return closePage<void>(context);
    send<void>(
      () => ref.read(zakatChangesProvider.notifier).saveProfile(changes),
      done: (strings, _) => strings.t('common.saved'),
      then: (_) => closePage<void>(context),
    );
  }

  Future<void> _pickStart() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(context, current: _start ?? today, first: firstEntryDay, last: today, today: today);
    if (picked != null && mounted) change(const {'hawl_starts_on'}, () => _start = picked);
  }

  /// Of a loan that is paid off only what is to pay by today is taken off, which is not what is left of it.
  String _about(ZakatChoice choice) {
    final amount = choice.amount;
    if (amount == null) return context.t('zakat.setup.no_amount');
    final words = moneyWords(ref, amount);
    return choice.type == 'scheduled_item'
        ? context.t(choice.isDeducted ? 'zakat.setup.parts_owed' : 'zakat.setup.parts_lent', {'amount': words})
        : words;
  }

  @override
  Widget build(BuildContext context) {
    final ZakatProfile(:start, :startHijri, :choices) = widget.profile;
    final strings = context.strings;
    final isUsual = choices.every((choice) => _counts[choice.key] == choice.byDefault);
    final muted = AppText.body.copyWith(color: AppColors.muted);
    return LeaveGuard(
      unsaved: _isChanged,
      saving: busy != null,
      child: AppPage(
        title: context.t('zakat.change'),
        bottom: saveButton(
          key: const Key('profile-save'),
          label: context.t('common.save'),
          fields: const ['hawl_starts_on'],
          onPressed: _save,
        ),
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              unsureChange('worth.form.unsure_change'),
              SectionTitle(title: context.t('zakat.setup.year')),
              Text(context.t('zakat.setup.year_text'), style: muted),
              const SizedBox(height: AppSpacing.md),
              FilterChips(
                label: context.t('zakat.setup.calendar'),
                children: [
                  for (final calendar in ZakatCalendar.values)
                    FilterChoice(
                      key: ValueKey('calendar-${calendar.name}'),
                      label: context.t('zakat.setup.${calendar.name}'),
                      selected: _calendar == calendar,
                      onTap: () => setState(() => _calendar = calendar),
                    ),
                ],
              ),
              const SizedBox(height: AppSpacing.sm),
              AppListCard(
                children: [
                  PickRow(
                    key: const Key('zakat-start'),
                    title: context.t('zakat.setup.began'),
                    value: _start == null ? null : formatIsoDay(strings, _start!),
                    none: context.t('worth.form.no_day'),
                    clearLabel: context.t('worth.form.clear'),
                    error: partError(error, 'hawl_starts_on'),
                    onPick: _pickStart,
                    onClear: () => change(const {'hawl_starts_on'}, () => _start = null),
                  ),
                ],
              ),
              const SizedBox(height: AppSpacing.sm),
              // Only of the saved day the API says what it is called in the other calendar.
              if (_calendar == ZakatCalendar.hijri && startHijri != null && _start == start)
                Text(
                  context.t('zakat.setup.is_day', {'date': hijriWords(strings, startHijri)}),
                  key: const Key('start-hijri'),
                  style: AppText.caption,
                ),
              Text(context.t('zakat.setup.rate_${_calendar.name}'), style: AppText.caption),
              const SectionGap(),
              SectionTitle(title: context.t('zakat.nisab.title')),
              Text(context.t('zakat.setup.nisab_text'), style: muted),
              const SizedBox(height: AppSpacing.md),
              FilterChips(
                label: context.t('zakat.nisab.title'),
                children: [
                  for (final basis in NisabBasis.values)
                    FilterChoice(
                      key: ValueKey('basis-${basis.name}'),
                      label: context.t('zakat.setup.by_${basis.name}'),
                      selected: _basis == basis,
                      onTap: () => setState(() => _basis = basis),
                    ),
                ],
              ),
              const SizedBox(height: AppSpacing.sm),
              Text(context.t('zakat.setup.${_basis.name}_text'), style: AppText.caption),
              const SectionGap(),
              SectionTitle(
                title: context.t('zakat.setup.what'),
                actionLabel: isUsual ? null : context.t('zakat.setup.usual'),
                onAction: isUsual
                    ? null
                    : () => setState(() {
                        for (final choice in choices) {
                          _counts[choice.key] = choice.byDefault;
                        }
                      }),
              ),
              Text(context.t(choices.isEmpty ? 'zakat.setup.nothing' : 'zakat.setup.what_text'), style: muted),
              for (final (title, group) in [
                ('zakat.setup.have', choices.where((choice) => !choice.isDeducted)),
                ('zakat.setup.owe', choices.where((choice) => choice.isDeducted)),
              ])
                if (group.isNotEmpty) ...[
                  const SizedBox(height: AppSpacing.lg),
                  Semantics(header: true, child: Text(context.t(title), style: AppText.rowTitle)),
                  const SizedBox(height: AppSpacing.sm),
                  AppListCard(
                    children: [
                      for (final choice in group)
                        AppSwitchRow(
                          key: ValueKey('choice-${choice.key}'),
                          title: isolate(choice.name),
                          caption: _about(choice),
                          value: _counts[choice.key]!,
                          onChanged: (counts) => setState(() => _counts[choice.key] = counts),
                        ),
                    ],
                  ),
                ],
              const SizedBox(height: AppSpacing.md),
              QuietLine(icon: LucideIcons.info, text: context.t('zakat.ask')),
            ],
          ),
        ],
      ),
    );
  }
}
