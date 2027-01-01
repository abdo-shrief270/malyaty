import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show pickDay;
import '../../holdings/holdings_feature.dart' show NumberField, WritingState, openOwned;
import '../../projects/projects_feature.dart' show addDays, lastWorkDay;
import '../../transactions/transactions_feature.dart' show PickRow, dayName, firstEntryDay, partError, todayOnPhone;
import '../domain/cost_center.dart';
import 'asset_words.dart';
import 'cost_centers_providers.dart';
import 'parts.dart';

/// Says that [reminder] was done, and when. [reading] is the last one of the odometer, which counts when none is typed.
/// Returns whether it is done. It needs its `canComplete`.
Future<bool> completeReminder(BuildContext context, AssetReminder reminder, {required int? reading}) async =>
    await openOwned<bool>(context, _DoneForm(reminder, reading)) ?? false;

/// Puts [reminder] off until a day. Returns whether it was. It needs its `canComplete`.
Future<bool> snoozeReminder(BuildContext context, AssetReminder reminder) async =>
    await openOwned<bool>(context, _LaterForm(reminder)) ?? false;

class _DoneForm extends ConsumerStatefulWidget {
  const _DoneForm(this.reminder, this.reading);

  final AssetReminder reminder;
  final int? reading;

  @override
  ConsumerState<_DoneForm> createState() => _DoneFormState();
}

class _DoneFormState extends ConsumerState<_DoneForm> with WritingState {
  /// Null for today, which the API knows better: it may be another day in the workspace.
  String? _day;
  final _odometer = TextEditingController();

  @override
  Map<String, String> get codes => costCenterCodes;

  @override
  void dispose() {
    _odometer.dispose();
    super.dispose();
  }

  bool get _asksOdometer => widget.reminder.dueOdometer != null;

  /// What counts when none is typed: it never goes back behind the last time.
  int? get _usual => switch ((widget.reading, widget.reminder.lastDoneOdometer)) {
    (final now?, final last?) => now > last ? now : last,
    (final now, final last) => now ?? last,
  };

  @override
  void refuse(Object why, {String at = 'save'}) {
    final misfit = AssetWords.now(context, ref).misfit(why, readKilometres(_odometer.text));
    super.refuse(misfit == null ? why : localValidation({'odometer': misfit}), at: at);
  }

  void _save() {
    final typed = _odometer.text.trim();
    final odometer = readKilometres(typed);
    final wrong = {
      if (_asksOdometer && typed.isNotEmpty && odometer == null)
        'odometer': context.t('cost_centers.log.missing.odometer')
      else if (_asksOdometer && typed.isEmpty && _usual == null && widget.reminder.repeatDistance != null)
        'odometer': context.t('cost_centers.reminder.done.needs_odometer'),
    };
    if (wrong.isNotEmpty) return refuse(localValidation(wrong));
    final reminder = widget.reminder;
    final words = AssetWords.now(context, ref);
    send(
      () => ref.read(costCenterChangesProvider.notifier).complete(reminder, {
        'done_on': ?_day,
        if (_asksOdometer) 'odometer': ?odometer,
      }),
      done: (strings, now) => now.isDone
          ? strings.t('cost_centers.reminder.done.done')
          : strings.t('cost_centers.reminder.done.next', {'when': words.due(now)}),
      then: (_) => closePage(context, true),
    );
  }

  @override
  Widget build(BuildContext context) {
    final words = AssetWords.of(context, ref);
    final usual = _usual;
    final last = widget.reminder.lastDoneOn;
    return _ActPage(
      title: context.t('cost_centers.reminder.done.action'),
      about: widget.reminder.title,
      text: context.t('cost_centers.reminder.done.text'),
      unsaved: _day != null || _odometer.text.trim().isNotEmpty,
      isSaving: busy != null,
      unsure: unsureChange('cost_centers.reminder.unsure'),
      button: saveButton(
        key: const Key('reminder-save'),
        label: context.t('cost_centers.reminder.done.save'),
        fields: ['done_on', if (_asksOdometer) 'odometer'],
        onPressed: _save,
      ),
      children: [
        _DayCard(
          title: context.t('cost_centers.reminder.done.day'),
          day: _day ?? todayOnPhone(ref),
          first: last ?? firstEntryDay,
          last: todayOnPhone(ref),
          error: partError(error, 'done_on'),
          // The reading is held against those of other days.
          onPicked: (day) => change(const {'done_on', 'odometer'}, () => _day = day),
        ),
        if (_asksOdometer) ...[
          const SectionGap(),
          NumberField(
            key: const Key('reminder-odometer'),
            controller: _odometer,
            label: context.t('cost_centers.log.odometer'),
            whole: true,
            help: usual == null
                ? null
                : context.t('cost_centers.reminder.done.odometer_hint', {'distance': words.km(usual)}),
            error: partError(error, 'odometer'),
            onChanged: () => change(const {'odometer'}, () {}),
          ),
        ],
      ],
    );
  }
}

class _LaterForm extends ConsumerStatefulWidget {
  const _LaterForm(this.reminder);

  final AssetReminder reminder;

  @override
  ConsumerState<_LaterForm> createState() => _LaterFormState();
}

class _LaterFormState extends ConsumerState<_LaterForm> with WritingState {
  /// Null for a week from now.
  String? _day;

  @override
  Map<String, String> get codes => costCenterCodes;

  String get _until => _day ?? addDays(todayOnPhone(ref), 7);

  void _save() => send(
    () => ref.read(costCenterChangesProvider.notifier).snooze(widget.reminder, _until),
    done: (strings, _) => strings.t('cost_centers.reminder.later.done'),
    then: (_) => closePage(context, true),
  );

  @override
  void refuse(Object why, {String at = 'save'}) {
    // Today is a day later in the workspace.
    final isToday = why is ValidationFailure && partError(why, 'until') != null;
    super.refuse(
      isToday ? localValidation({'until': context.t('cost_centers.reminder.later.after_today')}) : why,
      at: at,
    );
  }

  @override
  Widget build(BuildContext context) => _ActPage(
    title: context.t('cost_centers.reminder.later.action'),
    about: widget.reminder.title,
    text: context.t('cost_centers.reminder.later.text'),
    unsaved: _day != null,
    isSaving: busy != null,
    unsure: unsureChange('cost_centers.reminder.unsure'),
    button: saveButton(
      key: const Key('reminder-save'),
      label: context.t('cost_centers.reminder.later.save'),
      fields: const ['until'],
      onPressed: _save,
    ),
    children: [
      _DayCard(
        title: context.t('cost_centers.reminder.later.day'),
        day: _until,
        first: addDays(todayOnPhone(ref), 1),
        last: lastWorkDay,
        error: partError(error, 'until'),
        onPicked: (day) => change(const {'until'}, () => _day = day),
      ),
    ],
  );
}

/// A short form about one reminder.
class _ActPage extends StatelessWidget {
  const _ActPage({
    required this.title,
    required this.about,
    required this.text,
    required this.unsaved,
    required this.isSaving,
    required this.unsure,
    required this.button,
    required this.children,
  });

  final String title;
  final String about;
  final String text;
  final bool unsaved;
  final bool isSaving;
  final Widget unsure;
  final Widget button;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => LeaveGuard(
    unsaved: unsaved,
    saving: isSaving,
    child: AppPage(
      title: title,
      bottom: button,
      children: [
        Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            unsure,
            Text(about, style: AppText.sectionTitle),
            Text(text, style: AppText.body.copyWith(color: AppColors.muted)),
            const SectionGap(),
            ...children,
          ],
        ),
      ],
    ),
  );
}

class _DayCard extends ConsumerWidget {
  const _DayCard({
    required this.title,
    required this.day,
    required this.first,
    required this.last,
    required this.error,
    required this.onPicked,
  });

  final String title;
  final String day;
  final String first;
  final String last;
  final String? error;
  final ValueChanged<String> onPicked;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final today = todayOnPhone(ref);
    return AppListCard(
      children: [
        PickRow(
          key: const Key('reminder-day'),
          title: title,
          value: dayName(context, day, today),
          error: error,
          onPick: () async {
            final picked = await pickDay(
              context,
              current: day,
              // The phone may be a day behind the workspace.
              first: first.compareTo(last) > 0 ? last : first,
              last: last,
              today: today,
            );
            if (picked != null && context.mounted) onPicked(picked);
          },
        ),
      ],
    );
  }
}
