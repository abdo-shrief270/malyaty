import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show TileGrid, WorkTried, counted, isolate, workFailureMessage;
import '../../transactions/transactions_feature.dart'
    show PrivateNote, RecordRow, maxEntryAmount, mayBeRecorded, partError, todayOnPhone;
import '../domain/card.dart';
import 'card_screen.dart';

// The words and the looks of a credit card, the same in the list, on its page and on the home page.

/// The sentence for a write on a card that failed.
String cardFailureMessage(AppStrings strings, Object error, {WorkTried tried = WorkTried.act}) {
  if (error is ApiFailure && error.code == 'exchange_rate_missing') {
    final day = error.details['on'];
    return strings.t('transactions.error.no_rate', {'date': day is String ? formatIsoDay(strings, day) : ''});
  }
  return workFailureMessage(
    strings,
    error,
    tried: tried,
    codes: const {'balance_out_of_range': 'transactions.error.balance'},
  );
}

/// What to say about one that failed after its form was left. [lost] is the key for one nobody knows the end of, when it
/// made something new.
String leftCardMessage(AppStrings strings, ApiFailure failure, {String? lost, WorkTried tried = WorkTried.act}) =>
    switch (mayBeRecorded(failure)) {
      true => lost == null ? cardFailureMessage(strings, failure, tried: tried) : strings.t(lost),
      false => strings.t('leave.not_saved', {'reason': cardFailureMessage(strings, failure, tried: tried)}),
    };

/// What is wrong with an amount that has to be above zero, or null.
String? amountProblem(AppStrings strings, Money? amount) => switch (amount?.amount) {
  null => strings.t('validation.required'),
  <= 0 => strings.t('transactions.error.amount'),
  > maxEntryAmount => strings.t('amount.too_large'),
  _ => null,
};

/// Why a write failed, over its button. What is wrong at one of the [fields] stands there.
class CardError extends StatelessWidget {
  const CardError(this.error, {super.key, this.fields = const [], this.tried = WorkTried.act});

  final Object? error;
  final List<String> fields;
  final WorkTried tried;

  @override
  Widget build(BuildContext context) {
    final error = this.error;
    if (error == null) return const SizedBox.shrink();
    final atField = fields.any((field) => partError(error, field) != null);
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
      child: Semantics(
        liveRegion: true,
        child: Text(
          // The field may be out of sight.
          atField ? context.t('error.validation') : cardFailureMessage(context.strings, error, tried: tried),
          key: const Key('form-error'),
          style: AppText.body.copyWith(color: AppColors.danger),
        ),
      ),
    );
  }
}

int _daysFrom(String today, String day) =>
    DateTime.parse('${day}T00:00:00Z').difference(DateTime.parse('${today}T00:00:00Z')).inDays;

/// `Jan 25`, and with its year what is long ago or far ahead: near ones are clear without.
String cardDay(AppStrings strings, String day, {required String today}) {
  if (DateTime.tryParse(day) case final date? when _daysFrom(today, day).abs() < 330) {
    return strings.t('cards.day', {'day': date.day, 'month': strings.t('date.month.${date.month}')});
  }
  return formatIsoDay(strings, day);
}

/// What [now] says about the day to pay. An answer the phone kept is from another day: the days are counted again.
({String title, String when, bool isLate}) dueWords(AppStrings strings, CardToPay now, {required String today}) {
  final days = now.daysLeft ?? _daysFrom(today, now.dueOn);
  return (
    title: strings.t(days < 0 ? 'cards.pay.was_due' : 'cards.pay.by', {
      'date': cardDay(strings, now.dueOn, today: today),
    }),
    when: days == 0
        ? strings.t('cards.pay.today')
        : counted(strings, days < 0 ? 'cards.pay.late' : 'cards.pay.in', days.abs()),
    isLate: days < 0,
  );
}

/// `Nile Bank · •••• 1234`, or null when neither is known.
String? cardBank(CreditCard card) {
  final parts = [
    if (card.institution case final bank? when bank.isNotEmpty) isolate(bank),
    if (card.lastFour case final digits? when digits.isNotEmpty) isolate('•••• $digits'),
  ];
  return parts.isEmpty ? null : parts.join(' · ');
}

/// An amount with words under it, for the end of a row.
class FigureOver extends StatelessWidget {
  const FigureOver(this.amount, this.under, {super.key});

  final Money amount;
  final Widget under;

  @override
  Widget build(BuildContext context) => Column(
    mainAxisSize: MainAxisSize.min,
    crossAxisAlignment: CrossAxisAlignment.end,
    children: [
      MoneyText(amount, style: AppText.rowAmount, sign: MoneySign.none),
      under,
    ],
  );
}

/// A card in a list: what is to pay, and by when.
class CardRow extends ConsumerWidget {
  const CardRow(this.card, {super.key});

  final CreditCard card;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final now = card.toPay;
    final due = now == null ? null : dueWords(strings, now, today: todayOnPhone(ref));
    final available = card.available;
    final caption = switch (due) {
      _ when card.settings == null => strings.t('cards.list.no_settings'),
      final due? => due.title,
      _ when available != null && available.amount >= 0 => strings.t('cards.list.available', {
        'amount': ref.watch(moneyFormatterProvider).format(available),
      }),
      _ => strings.t('cards.pay.nothing'),
    };
    return RecordRow(
      title: card.name,
      lines: [
        Text(caption, style: AppText.caption),
        if (card.isPrivate) const PrivateNote(),
      ],
      amount: FigureOver(
        now?.amount ?? card.used,
        due == null
            ? Text(strings.t('cards.limit.used'), style: AppText.caption)
            : StatusText(due.when, color: due.isLate ? AppColors.danger : AppColors.attention),
      ),
      onTap: () => openCard(context, card.id),
    );
  }
}

/// What is to pay and by when, and the least that can be paid. With nothing to pay it says when the next statement comes.
class CardDue extends ConsumerWidget {
  const CardDue(this.card, {super.key});

  final CreditCard card;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final today = todayOnPhone(ref);
    final format = ref.watch(moneyFormatterProvider).format;
    final now = card.toPay;
    final due = now == null ? null : dueWords(strings, now, today: today);
    final isLate = due?.isLate ?? false;
    final late = card.overdue;
    final about = switch ((now, due)) {
      (final now?, final due?) =>
        now.least.amount > 0
            ? strings.t('cards.pay.about', {'when': due.when, 'amount': format(now.least)})
            : strings.t('cards.pay.about_least_paid', {'when': due.when}),
      _ when card.period != null => strings.t('cards.pay.next_statement', {
        'date': cardDay(strings, card.period!.closesOn, today: today),
      }),
      _ => null,
    };
    return MergeSemantics(
      child: Column(
        key: const Key('card-due'),
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(due?.title ?? strings.t('cards.pay.nothing'), style: AppText.heroLabel),
          if (now != null) MoneyText(now.amount, style: AppText.heroFigure, sign: MoneySign.none),
          if (about != null)
            Text(
              about,
              style: AppText.body.copyWith(
                color: isLate ? AppColors.danger : AppColors.muted,
                fontWeight: isLate ? FontWeight.w600 : null,
              ),
            ),
          // Only when it is not all of it.
          if (late != null && now != null && !isLate && late.amount < now.amount.amount)
            Text(
              strings.t('cards.pay.part_late', {'amount': format(late)}),
              key: const Key('card-late'),
              style: AppText.body.copyWith(color: AppColors.danger, fontWeight: FontWeight.w600),
            ),
        ],
      ),
    );
  }
}

/// The limit: what is used, what the bank keeps for instalments that are still to come, and what can still be used.
class CardLimit extends ConsumerWidget {
  const CardLimit(this.card, {super.key});

  final CreditCard card;

  static final _keptColor = AppColors.primary.withValues(alpha: 0.5);

  /// The dot of what is left: the bar's own fill is too faint for a dot on the card.
  static final _restColor = AppColors.muted.withValues(alpha: 0.35);

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final parts = limitParts(card);
    final available = card.available;
    final isPassed = (available?.amount ?? 0) < 0;
    Widget part(int percent, Color color) => Expanded(
      flex: percent,
      child: ColoredBox(color: color, child: const SizedBox.expand()),
    );
    final rest = 100 - parts.used - parts.kept;
    return AppCard(
      key: const Key('card-limit'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Semantics(
            header: true,
            child: Text(
              context.t('cards.limit.title', {
                'amount': ref.watch(moneyFormatterProvider).format(card.settings!.limit),
              }),
              style: AppText.sectionTitle,
            ),
          ),
          const SizedBox(height: AppSpacing.md),
          // The figures under it say the same.
          ExcludeSemantics(
            child: ClipRRect(
              borderRadius: BorderRadius.circular(AppRadius.pill),
              child: SizedBox(
                height: 14,
                child: Row(
                  spacing: 2,
                  children: [
                    if (parts.used > 0) part(parts.used, AppColors.primary),
                    if (parts.kept > 0) part(parts.kept, _keptColor),
                    if (rest > 0) part(rest, AppColors.line),
                  ],
                ),
              ),
            ),
          ),
          const SizedBox(height: AppSpacing.md),
          TileGrid(
            children: [
              _LimitFigure('used', card.used, AppColors.primary),
              _LimitFigure('kept', card.kept, _keptColor),
              if (available != null)
                isPassed
                    ? _LimitFigure('passed', Money(-available.amount, available.currency), AppColors.danger)
                    : _LimitFigure('available', available, _restColor),
            ],
          ),
        ],
      ),
    );
  }
}

class _LimitFigure extends StatelessWidget {
  const _LimitFigure(this.what, this.amount, this.color);

  final String what;
  final Money amount;
  final Color color;

  @override
  Widget build(BuildContext context) => MergeSemantics(
    key: ValueKey('limit-$what'),
    child: Row(
      spacing: AppSpacing.sm,
      children: [
        Container(
          width: 10,
          height: 10,
          decoration: BoxDecoration(color: color, shape: BoxShape.circle),
        ),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              if (what == 'passed')
                StatusText(context.t('cards.limit.passed'), color: AppColors.danger)
              else
                Text(context.t('cards.limit.$what'), style: AppText.caption),
              MoneyText(amount, style: AppText.rowAmount, sign: MoneySign.none),
            ],
          ),
        ),
      ],
    ),
  );
}

/// What an empty list of cards says, and how to get the first one.
class NoCards extends StatelessWidget {
  const NoCards({super.key, required this.onAdd});

  /// Null for who may add no account.
  final VoidCallback? onAdd;

  @override
  Widget build(BuildContext context) => EmptyState(
    message: context.t(onAdd == null ? 'cards.empty_ask' : 'cards.empty'),
    actionLabel: onAdd == null ? null : context.t('accounts.add'),
    actionIcon: LucideIcons.plus,
    onAction: onAdd,
  );
}

/// A short form in a sheet: what it is, its fields, and the buttons to save it and to leave.
class SheetForm extends StatelessWidget {
  const SheetForm({
    super.key,
    required this.title,
    required this.text,
    required this.saveLabel,
    required this.busy,
    required this.onSave,
    required this.children,
  });

  final String title;
  final String text;
  final String saveLabel;
  final bool busy;
  final VoidCallback onSave;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => Padding(
    padding: EdgeInsetsDirectional.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
    child: SingleChildScrollView(
      padding: const EdgeInsetsDirectional.all(AppSpacing.gutter),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          Semantics(header: true, child: Text(title, style: AppText.sectionTitle)),
          Text(text, style: AppText.body.copyWith(color: AppColors.muted)),
          const SizedBox(height: AppSpacing.lg),
          ...children,
          Row(
            spacing: AppSpacing.md,
            children: [
              Expanded(
                flex: 2,
                child: AppButton(key: const Key('sheet-save'), label: saveLabel, loading: busy, onPressed: onSave),
              ),
              Expanded(
                child: AppButton(
                  key: const Key('sheet-cancel'),
                  label: context.t('common.cancel'),
                  kind: AppButtonKind.secondary,
                  onPressed: () => unawaited(Navigator.of(context).maybePop()),
                ),
              ),
            ],
          ),
        ],
      ),
    ),
  );
}
