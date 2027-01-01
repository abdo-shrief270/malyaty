import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../projects/projects_feature.dart' show isolate;
import '../../transactions/transactions_feature.dart'
    show PickRow, dayName, firstEntryDay, maxEntryAmount, partError, todayOnPhone;
import '../domain/holding.dart';
import 'holding_screen.dart';
import 'holdings_providers.dart';
import 'parts.dart';
import 'saving.dart';

/// Opens the form for a new estimate of [holding]. It needs its `canUpdate`, and is not for gold.
Future<void> valueHolding(BuildContext context, Holding holding) => openOwned<void>(context, _ValueForm(holding));

/// Opens the form that says since when [holding] is sold or gone. It needs its `canUpdate`.
Future<void> endHolding(BuildContext context, Holding holding) => openOwned<void>(context, _EndForm(holding));

/// What something is worth, today or on an earlier day. There is one estimate a day: another one takes its place.
class _ValueForm extends ConsumerStatefulWidget {
  const _ValueForm(this.holding);

  final Holding holding;

  @override
  ConsumerState<_ValueForm> createState() => _ValueFormState();
}

class _ValueFormState extends ConsumerState<_ValueForm> with WritingState {
  Money? _amount;
  bool _unreadable = false;

  /// Null for today, which the API knows better: it may be another day in the workspace. Of something that ended it is the
  /// last day.
  late String? _day = widget.holding.endedOn;

  static const _fields = ['amount', 'valued_on'];

  @override
  Map<String, String> get codes => holdingCodes;

  void _save() {
    final strings = context.strings;
    final missing = {
      // It may be worth nothing any more.
      if (_unreadable)
        'amount': strings.t('amount.number')
      else if (_amount == null)
        'amount': strings.t('worth.value.missing')
      else if (_amount!.amount > maxEntryAmount)
        'amount': strings.t('amount.too_large'),
    };
    if (missing.isNotEmpty) return refuse(localValidation(missing));
    send(
      () => ref.read(holdingChangesProvider.notifier).value(widget.holding.id, {
        'amount': _amount!.toJson(),
        'valued_on': ?_day,
      }, once: once),
      done: (strings, _) => strings.t('worth.value.done'),
      then: (_) => closePage<void>(context),
      lost: 'worth.value.unsure.left',
    );
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final holding = widget.holding;
    final today = todayOnPhone(ref);
    final ended = holding.endedOn;
    return LeaveGuard(
      unsaved: _amount != null || _unreadable || _day != ended,
      saving: busy != null,
      child: AppPage(
        title: context.t('worth.value.action'),
        bottom: saveButton(
          key: const Key('value-save'),
          label: context.t('worth.value.save'),
          fields: _fields,
          onPressed: _save,
        ),
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              unsureNew(
                'worth.value.unsure',
                lookPermission: 'holdings.view',
                onLook: () => openHolding(context, holding.id),
                onAgain: _save,
              ),
              Text(context.t('worth.value.title', {'name': isolate(holding.name)}), style: AppText.sectionTitle),
              Text(context.t('worth.value.text'), style: AppText.body.copyWith(color: AppColors.muted)),
              const SectionGap(),
              AmountField(
                key: const Key('value-amount'),
                label: context.t('worth.value.amount'),
                currency: holding.currency,
                autofocus: true,
                error: partError(error, 'amount'),
                onUnreadable: (unreadable) => _unreadable = unreadable,
                onChanged: (amount) => change(const {'amount'}, () => _amount = amount),
              ),
              const SectionGap(),
              _DayCard(
                title: context.t('worth.value.day'),
                day: _day,
                first: holding.since,
                last: ended != null && ended.compareTo(today) < 0 ? ended : today,
                today: today,
                error: partError(error, 'valued_on'),
                onPicked: (day) => change(const {'valued_on'}, () => _day = day),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

/// It was sold, came to its end or is gone: it is put away with its last day. What it brought is a transaction of its own.
class _EndForm extends ConsumerStatefulWidget {
  const _EndForm(this.holding);

  final Holding holding;

  @override
  ConsumerState<_EndForm> createState() => _EndFormState();
}

class _EndFormState extends ConsumerState<_EndForm> with WritingState {
  /// Null for today, as the API knows it.
  late String? _day = widget.holding.endedOn;

  @override
  Map<String, String> get codes => holdingCodes;

  void _save() => send(
    () => ref.read(holdingChangesProvider.notifier).save(widget.holding.id, {'is_archived': true, 'ended_on': ?_day}),
    done: (strings, _) => strings.t('worth.end.done'),
    then: (_) => closePage<void>(context),
  );

  @override
  Widget build(BuildContext context) {
    final holding = widget.holding;
    final today = todayOnPhone(ref);
    return LeaveGuard(
      unsaved: _day != holding.endedOn,
      saving: busy != null,
      child: AppPage(
        title: context.t('worth.end.action'),
        bottom: saveButton(
          key: const Key('end-save'),
          label: context.t('worth.end.save'),
          fields: const ['ended_on'],
          onPressed: _save,
        ),
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              unsureChange('worth.form.unsure_change'),
              Text(context.t('worth.end.title', {'name': isolate(holding.name)}), style: AppText.sectionTitle),
              Text(context.t('worth.end.text'), style: AppText.body.copyWith(color: AppColors.muted)),
              const SectionGap(),
              _DayCard(
                title: context.t('worth.end.day'),
                day: _day,
                first: holding.since,
                last: today,
                today: today,
                error: partError(error, 'ended_on'),
                onPicked: (day) => change(const {'ended_on'}, () => _day = day),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

/// The day something holds from, today while none is chosen. Only the days it was theirs can be.
class _DayCard extends StatelessWidget {
  const _DayCard({
    required this.title,
    required this.day,
    required this.first,
    required this.last,
    required this.today,
    required this.error,
    required this.onPicked,
  });

  final String title;
  final String? day;
  final String? first;
  final String last;
  final String today;
  final String? error;
  final ValueChanged<String> onPicked;

  @override
  Widget build(BuildContext context) => AppListCard(
    children: [
      PickRow(
        key: const Key('form-day'),
        title: title,
        value: dayName(context, day ?? today, today),
        error: error,
        onPick: () async {
          final from = first ?? firstEntryDay;
          final picked = await pickDay(
            context,
            current: day ?? today,
            // The phone may be a day behind the workspace.
            first: from.compareTo(last) > 0 ? last : from,
            last: last,
            today: today,
          );
          if (picked != null && context.mounted) onPicked(picked);
        },
      ),
    ],
  );
}
