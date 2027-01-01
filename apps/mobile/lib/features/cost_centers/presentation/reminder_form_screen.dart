import 'package:flutter/foundation.dart' show mapEquals;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/json.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../holdings/holdings_feature.dart' show NumberField, WritingState, moneyProblem, openOwned;
import '../../projects/projects_feature.dart' show ChosenMark, lastWorkDay;
import '../../scheduled/scheduled_feature.dart' show HiddenAmount;
import '../../transactions/transactions_feature.dart'
    show PickRow, baseCurrencyProvider, dayName, firstEntryDay, partError, todayOnPhone;
import '../domain/cost_center.dart';
import 'asset_words.dart';
import 'cost_centers_providers.dart';
import 'parts.dart';

/// Opens the form for something to remember about [one]. With [hasDistance] it can be due at an odometer. It needs
/// `cost_centers.create`.
Future<void> addReminder(BuildContext context, CostCenter one, {required bool hasDistance}) =>
    openOwned<void>(context, _ReminderForm(assetId: one.id, hasDistance: hasDistance));

/// Changes [reminder]. It needs its `canUpdate`.
Future<void> changeReminder(BuildContext context, AssetReminder reminder, {required bool hasDistance}) =>
    openOwned<void>(context, _ReminderForm(assetId: reminder.assetId, reminder: reminder, hasDistance: hasDistance));

/// Something to remember: on a day, at an odometer, or whichever of both comes first; once, or again and again. Another day
/// or odometer opens what is done or put off. A change sends only what is different.
class _ReminderForm extends ConsumerStatefulWidget {
  const _ReminderForm({required this.assetId, required this.hasDistance, this.reminder});

  final String assetId;
  final bool hasDistance;

  /// Null for a new one.
  final AssetReminder? reminder;

  @override
  ConsumerState<_ReminderForm> createState() => _ReminderFormState();
}

class _ReminderFormState extends ConsumerState<_ReminderForm> with WritingState {
  static String _text(int? number) => number == null ? '' : '$number';

  late final _title = TextEditingController(text: widget.reminder?.title);
  late String? _day = widget.reminder?.dueOn;
  late int? _months = widget.reminder?.repeatMonths;
  late final _odometer = TextEditingController(text: _text(widget.reminder?.dueOdometer));
  late final _distance = TextEditingController(text: _text(widget.reminder?.repeatDistance));
  late Money? _amount = widget.reminder?.amount;
  bool _unreadable = false;

  /// The amount of something that exists stays hidden here too, until the person wants to change it.
  late bool _amountShown = widget.reminder?.amount == null || !ref.read(balanceHiddenProvider);
  late final Json _before = _now();
  late final ({String odometer, String distance}) _typedBefore = (odometer: _odometer.text, distance: _distance.text);

  static const _fields = ['title', 'due_on', 'repeat_months', 'due_odometer', 'repeat_distance', 'amount'];
  static const _usualMonths = [1, 3, 6, 12, 24, 36];

  @override
  Map<String, String> get codes => costCenterCodes;

  bool get _isNew => widget.reminder == null;
  bool get _asksDistance => widget.hasDistance || widget.reminder?.dueOdometer != null;
  bool get _hasOdometer => _asksDistance && _odometer.text.trim().isNotEmpty;

  @override
  void initState() {
    super.initState();
    (_before, _typedBefore);
  }

  @override
  void dispose() {
    for (final field in [_title, _odometer, _distance]) {
      field.dispose();
    }
    super.dispose();
  }

  Json _now() {
    final odometer = _hasOdometer ? readKilometres(_odometer.text, least: 1) : null;
    return {
      'title': _title.text.trim(),
      'due_on': _day,
      'repeat_months': _day == null ? null : _months,
      'due_odometer': odometer,
      'repeat_distance': odometer == null ? null : readKilometres(_distance.text, least: 1, most: maxRepeatDistance),
      'amount': _amount,
    };
  }

  Map<String, String> _wrong(Json now) {
    final strings = context.strings;
    final number = strings.t('cost_centers.log.missing.odometer');
    return {
      if (now['title'] == '') 'title': strings.t('cost_centers.reminder.form.missing_title'),
      if (_day == null && !_hasOdometer)
        'due_on': strings.t(
          _asksDistance ? 'cost_centers.reminder.form.missing_when' : 'cost_centers.reminder.form.missing_day',
        ),
      if (_hasOdometer && now['due_odometer'] == null)
        'due_odometer': number
      else if (_hasOdometer && _distance.text.trim().isNotEmpty && now['repeat_distance'] == null)
        'repeat_distance': number,
      'amount': ?moneyProblem(strings, _amount, isUnreadable: _unreadable),
    };
  }

  void _save() {
    final now = _now();
    final wrong = _wrong(now);
    if (wrong.isNotEmpty) return refuse(localValidation(wrong));
    final reminder = widget.reminder;
    final body = {
      for (final MapEntry(:key, :value) in now.entries)
        if (reminder == null ? value != null : value != _before[key]) key: value is Money ? value.toJson() : value,
    };
    if (body.isEmpty) return closePage<void>(context);
    final changes = ref.read(costCenterChangesProvider.notifier);
    send(
      () => reminder == null ? changes.addReminder(widget.assetId, body) : changes.saveReminder(reminder, body),
      done: (strings, _) => strings.t(reminder == null ? 'cost_centers.reminder.added' : 'common.saved'),
      then: (_) => closePage<void>(context),
      lost: reminder == null ? 'cost_centers.reminder.form.unsure_new' : null,
    );
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(
      context,
      current: _day ?? today,
      first: firstEntryDay,
      last: lastWorkDay,
      today: today,
    );
    if (picked != null && mounted) change(const {'due_on', 'due_odometer'}, () => _day = picked);
  }

  Future<void> _pickMonths() async {
    final words = AssetWords.now(context, ref);
    final choices = {..._usualMonths, ?widget.reminder?.repeatMonths}.toList()..sort();
    final picked = await showAppSheet<({int? months})>(
      context,
      title: context.t('cost_centers.reminder.form.again'),
      builder: (context) => AppListCard(
        children: [
          for (final months in [null, ...choices])
            AppListRow(
              key: ValueKey('months-${months ?? 'once'}'),
              title: months == null ? context.t('cost_centers.reminder.form.once') : words.everyMonths(months),
              trailing: months == _months ? const ChosenMark() : null,
              onTap: () => Navigator.of(context).pop((months: months)),
            ),
        ],
      ),
    );
    if (picked != null && mounted) change(const {'repeat_months'}, () => _months = picked.months);
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final words = AssetWords.of(context, ref);
    return LeaveGuard(
      unsaved:
          _unreadable ||
          !mapEquals(_now(), _before) ||
          (odometer: _odometer.text, distance: _distance.text) != _typedBefore,
      saving: busy != null,
      child: AppPage(
        title: context.t(_isNew ? 'cost_centers.reminder.form.add_title' : 'cost_centers.reminder.form.edit_title'),
        bottom: saveButton(
          key: const Key('reminder-save'),
          label: context.t(_isNew ? 'cost_centers.reminder.form.add' : 'common.save'),
          fields: _fields,
          onPressed: _save,
        ),
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (!_isNew)
                unsureChange('cost_centers.form.unsure_change')
              else if (unsure != null) ...[
                Semantics(
                  liveRegion: true,
                  child: NoticeCard(
                    key: const Key('form-unsure'),
                    icon: LucideIcons.info,
                    message: context.t('cost_centers.reminder.form.unsure_new'),
                  ),
                ),
                const SectionGap(),
              ],
              AppTextField(
                key: const Key('reminder-title'),
                controller: _title,
                label: context.t('cost_centers.reminder.form.title'),
                hint: context.t(
                  widget.hasDistance
                      ? 'cost_centers.reminder.form.title_hint_car'
                      : 'cost_centers.reminder.form.title_hint',
                ),
                error: partError(error, 'title'),
                maxLength: 150,
                textInputAction: TextInputAction.next,
                onChanged: (_) => change(const {'title'}, () {}),
              ),
              if (_asksDistance) ...[
                const SectionGap(),
                Text(
                  context.t('cost_centers.reminder.form.text'),
                  style: AppText.body.copyWith(color: AppColors.muted),
                ),
              ],
              const SectionGap(),
              AppListCard(
                children: [
                  PickRow(
                    key: const Key('reminder-day'),
                    title: context.t('cost_centers.reminder.form.day'),
                    value: _day == null ? null : dayName(context, _day!, todayOnPhone(ref)),
                    none: context.t('cost_centers.picker.choose'),
                    error: partError(error, 'due_on'),
                    onPick: _pickDay,
                    clearLabel: context.t('transactions.filter.clear_one'),
                    onClear: () => change(const {'due_on', 'repeat_months'}, () => _day = null),
                  ),
                  if (_day != null)
                    PickRow(
                      key: const Key('reminder-months'),
                      title: context.t('cost_centers.reminder.form.again'),
                      value: _months == null
                          ? context.t('cost_centers.reminder.form.once')
                          : words.everyMonths(_months!),
                      error: partError(error, 'repeat_months'),
                      onPick: _pickMonths,
                    ),
                ],
              ),
              if (_asksDistance) ...[
                const SectionGap(),
                NumberField(
                  key: const Key('reminder-odometer'),
                  controller: _odometer,
                  label: context.t('cost_centers.reminder.form.odometer'),
                  whole: true,
                  error: partError(error, 'due_odometer'),
                  onChanged: () => change(const {'due_odometer', 'due_on', 'repeat_distance'}, () {}),
                ),
                if (_hasOdometer) ...[
                  const SectionGap(),
                  NumberField(
                    key: const Key('reminder-distance'),
                    controller: _distance,
                    label: context.t('cost_centers.reminder.form.distance'),
                    whole: true,
                    help: context.t('cost_centers.reminder.form.distance_hint'),
                    error: partError(error, 'repeat_distance'),
                    onChanged: () => change(const {'repeat_distance'}, () {}),
                  ),
                ],
              ],
              const SectionGap(),
              if (_amountShown)
                AmountField(
                  key: const Key('reminder-amount'),
                  label: context.t('cost_centers.reminder.form.amount'),
                  currency: widget.reminder?.amount?.currency ?? ref.watch(baseCurrencyProvider),
                  initialAmount: widget.reminder?.amount?.amount,
                  help: context.t('cost_centers.reminder.form.amount_hint'),
                  error: partError(error, 'amount'),
                  onUnreadable: (unreadable) => _unreadable = unreadable,
                  onChanged: (amount) => change(const {'amount'}, () => _amount = amount),
                )
              else
                HiddenAmount(
                  key: const Key('reminder-amount-hidden'),
                  title: context.t('cost_centers.reminder.form.amount'),
                  amount: _amount,
                  onShow: () => setState(() => _amountShown = true),
                ),
            ],
          ),
        ],
      ),
    );
  }
}
