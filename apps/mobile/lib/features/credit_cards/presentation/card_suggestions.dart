import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../projects/projects_feature.dart' show workOwnerProvider;
import '../../scheduled/scheduled_feature.dart' show HiddenAmount;
import '../../transactions/transactions_feature.dart'
    show OnceKey, OwnerGuard, PickRow, dayName, firstEntryDay, mayBeRecorded, partError, todayOnPhone;
import '../domain/card.dart';
import 'cards_providers.dart';
import 'parts.dart';

/// What the bank has probably taken from the card, as quiet lines: nothing is recorded until somebody says so, and a no
/// is not asked again on this phone.
class CardSuggestions extends ConsumerWidget {
  const CardSuggestions(this.card, {super.key});

  final CreditCard card;

  void _refuse(BuildContext context, WidgetRef ref, String about) {
    ref.read(refusedSuggestionsProvider(card.id).notifier).add(about);
    showAppMessage(context, context.t('cards.suggestions.left_out'));
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final refused = ref.watch(refusedSuggestionsProvider(card.id));
    final today = todayOnPhone(ref);
    // Nobody waits for it: while it loads, and when it does not come, there is just no question.
    final asked = [
      ...?ref.watch(suggestionsProvider(card.id)).value?.value.where((one) => !refused.contains(one.about(today))),
    ];
    if (asked.isEmpty) return const SizedBox.shrink();
    final format = ref.watch(moneyFormatterProvider).format;
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section),
      child: Column(
        key: const Key('card-suggestions'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SectionTitle(title: context.t('cards.suggestions.title')),
          const SizedBox(height: AppSpacing.sm),
          AppListCard(
            children: [
              for (final one in asked)
                Padding(
                  key: ValueKey('suggestion-${one.kind.api}'),
                  padding: const EdgeInsetsDirectional.symmetric(
                    horizontal: AppSpacing.cardPadding,
                    vertical: AppSpacing.md,
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    spacing: AppSpacing.sm,
                    children: [
                      Text(
                        context.t('cards.suggestions.${one.kind.api}', {'amount': format(one.amount)}),
                        style: AppText.body,
                      ),
                      Wrap(
                        spacing: AppSpacing.sm,
                        runSpacing: AppSpacing.sm,
                        children: [
                          _button(context, 'record', one, () => _recordFee(context, card, one)),
                          _button(context, 'no', one, () => _refuse(context, ref, one.about(today))),
                        ],
                      ),
                    ],
                  ),
                ),
            ],
          ),
        ],
      ),
    );
  }

  Widget _button(BuildContext context, String what, CardSuggestion one, VoidCallback onPressed) {
    final label = context.t('cards.suggestions.$what');
    return Semantics(
      // Said to who hears the buttons without the line over them.
      label: context.t('cards.suggestions.about', {
        'action': label,
        'what': context.t('cards.suggestions.names.${one.kind.api}'),
      }),
      button: true,
      onTap: onPressed,
      excludeSemantics: true,
      child: AppButton(
        key: ValueKey('suggestion-$what-${one.kind.api}'),
        label: label,
        kind: AppButtonKind.secondary,
        expand: false,
        onPressed: onPressed,
      ),
    );
  }
}

/// Asks how much the bank really took, with what was worked out filled in, and records it.
Future<void> _recordFee(BuildContext context, CreditCard card, CardSuggestion suggestion) => showModalBottomSheet<void>(
  context: context,
  isScrollControlled: true,
  useSafeArea: true,
  // Pulling it down would throw away what was typed without a question.
  enableDrag: false,
  showDragHandle: false,
  builder: (_) => OwnerGuard(
    isSheet: true,
    child: _FeeSheet(card: card, suggestion: suggestion),
  ),
);

class _FeeSheet extends ConsumerStatefulWidget {
  const _FeeSheet({required this.card, required this.suggestion});

  final CreditCard card;
  final CardSuggestion suggestion;

  @override
  ConsumerState<_FeeSheet> createState() => _FeeSheetState();
}

class _FeeSheetState extends ConsumerState<_FeeSheet> {
  CardSuggestion get _suggestion => widget.suggestion;

  late Money? _amount = _suggestion.amount;

  /// Null for today of the workspace.
  String? _day;
  late bool _amountShown = !ref.read(balanceHiddenProvider);
  final _once = OnceKey();
  bool _touched = false;
  bool _busy = false;

  /// Nobody knows whether a try was recorded. It is said until it is known, whatever became of a later one.
  bool _unsure = false;
  Object? _error;

  void _change(String field, VoidCallback change) => setState(() {
    change();
    _touched = true;
    _error = withoutFields(_error, {field});
  });

  Future<void> _save() async {
    final amount = _amount;
    if (amountProblem(context.strings, amount) case final problem?) {
      return setState(() {
        _error = localValidation({'amount': problem});
        _amountShown = true;
      });
    }
    final Json body = {
      'kind': _suggestion.kind.api,
      'statement_id': _suggestion.statementId,
      if (amount != _suggestion.amount) 'amount': amount!.toJson(),
      'occurred_on': ?_day,
    };
    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the sheet or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    final now = ref.read(clockProvider);
    try {
      final waits = await ref.read(cardChangesProvider.notifier).record(widget.card.id, body, once: _once);
      if (!isHere()) return;
      messages.say(messages.strings.t(waits ? 'transactions.needs_approval' : 'transactions.added'));
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (!isHere() || failure is UnauthenticatedFailure) return;
      if (isGoneSuggestion(failure)) {
        // After a lost answer it is the try before this one that recorded it.
        messages.say(
          _unsure && failure.code == 'suggestion_gone'
              ? messages.strings.t('transactions.added')
              : cardFailureMessage(messages.strings, failure),
        );
        if (mounted) closePage<void>(context);
        return;
      }
      if (!mounted || !isPageOpen(context)) return messages.say(leftCardMessage(messages.strings, failure));
      // It is recorded once for each statement and kind.
      _once.forgetIfStuck(failure, now());
      setState(() {
        _busy = false;
        _unsure = _unsure || mayBeRecorded(failure);
        _error = mayBeRecorded(failure) ? null : failure;
        if (partError(failure, 'amount') != null) _amountShown = true;
      });
    }
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(context, current: _day ?? today, first: firstEntryDay, last: today, today: today);
    if (picked != null && mounted) _change('occurred_on', () => _day = picked);
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final today = todayOnPhone(ref);
    return LeaveGuard(
      unsaved: _touched,
      saving: _busy,
      child: SheetForm(
        key: const Key('fee-sheet'),
        title: context.t('cards.fee.title.${_suggestion.kind.api}'),
        text: context.t('cards.fee.text'),
        saveLabel: context.t('cards.suggestions.record'),
        busy: _busy,
        onSave: _save,
        children: [
          if (_amountShown)
            AmountField(
              key: const Key('fee-amount'),
              label: context.t('cards.fee.amount'),
              currency: _suggestion.amount.currency,
              initialAmount: _amount?.amount,
              error: partError(_error, 'amount'),
              onChanged: (amount) => _change('amount', () => _amount = amount),
            )
          else
            HiddenAmount(
              key: const Key('fee-amount-hidden'),
              title: context.t('cards.fee.amount'),
              amount: _amount,
              onShow: () => setState(() => _amountShown = true),
            ),
          const SizedBox(height: AppSpacing.md),
          AppListCard(
            children: [
              PickRow(
                key: const Key('fee-day'),
                title: context.t('transactions.day'),
                value: dayName(context, _day ?? today, today),
                error: partError(_error, 'occurred_on'),
                onPick: _busy ? null : _pickDay,
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.lg),
          if (_unsure)
            Padding(
              padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
              child: Semantics(
                liveRegion: true,
                child: NoticeCard(key: const Key('fee-unsure'), message: context.t('cards.fee.unsure')),
              ),
            ),
          CardError(_error, fields: const ['amount', 'occurred_on']),
        ],
      ),
    );
  }
}
