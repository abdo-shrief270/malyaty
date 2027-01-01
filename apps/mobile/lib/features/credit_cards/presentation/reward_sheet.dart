import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../projects/projects_feature.dart' show workOwnerProvider;
import '../../scheduled/scheduled_feature.dart' show NumberField;
import '../../transactions/transactions_feature.dart'
    show OnceKey, OwnerGuard, PickRow, UnsureNotice, dayName, firstEntryDay, mayBeRecorded, partError, todayOnPhone;
import '../domain/card.dart';
import 'cards_providers.dart';
import 'parts.dart';

/// Writes down cashback or points that [card] gave, as its settings say it gives. It needs `can.update`.
Future<void> addReward(BuildContext context, CreditCard card, RewardType kind) => showModalBottomSheet<void>(
  context: context,
  isScrollControlled: true,
  useSafeArea: true,
  // Pulling it down would throw away what was typed without a question.
  enableDrag: false,
  showDragHandle: false,
  builder: (_) => OwnerGuard(
    isSheet: true,
    child: _RewardSheet(card: card, kind: kind),
  ),
);

class _RewardSheet extends ConsumerStatefulWidget {
  const _RewardSheet({required this.card, required this.kind});

  final CreditCard card;
  final RewardType kind;

  @override
  ConsumerState<_RewardSheet> createState() => _RewardSheetState();
}

class _RewardSheetState extends ConsumerState<_RewardSheet> {
  bool get _isPoints => widget.kind == RewardType.points;

  final _points = TextEditingController();
  final _note = TextEditingController();

  /// Minor units, or points.
  int? _value;

  /// Null for today, which the API knows better: it may be another day in the workspace.
  String? _day;
  final _once = OnceKey();
  bool _touched = false;
  bool _busy = false;

  /// Said until it is known: what an earlier try added is there, whatever became of a later one.
  ({ApiFailure failure, bool isStuck})? _unsure;
  Object? _error;

  @override
  void dispose() {
    _points.dispose();
    _note.dispose();
    super.dispose();
  }

  void _change(String field, VoidCallback change) => setState(() {
    change();
    _touched = true;
    _error = withoutFields(_error, {field});
  });

  String? _problem() {
    if (!_isPoints) {
      return amountProblem(context.strings, _value == null ? null : Money(_value!, widget.card.currency));
    }
    return (_value ?? 0) > 0 ? null : context.t('cards.rewards.missing_points');
  }

  Future<void> _save() async {
    if (_busy) return;
    if (_problem() case final problem?) return setState(() => _error = localValidation({'value': problem}));
    final note = _note.text.trim();
    final Json body = {
      'kind': widget.kind.name,
      'value': _value,
      'earned_on': ?_day,
      if (note.isNotEmpty) 'note': note,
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
      await ref.read(cardChangesProvider.notifier).addReward(widget.card.id, body, once: _once);
      if (!isHere()) return;
      messages.say(messages.strings.t('cards.rewards.added'));
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (!isHere() || failure is UnauthenticatedFailure) return;
      if (!mounted || !isPageOpen(context)) return messages.say(leftCardMessage(messages.strings, failure));
      setState(() {
        _busy = false;
        if (mayBeRecorded(failure)) {
          _unsure = (failure: failure, isStuck: _once.isStuck(failure, now()));
        } else {
          _error = failure;
        }
      });
    }
  }

  /// Somebody looked, and it is not there: it is added as something new.
  void _saveAsNew() {
    _once.forget();
    _save();
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(context, current: _day ?? today, first: firstEntryDay, last: today, today: today);
    if (picked != null && mounted) _change('earned_on', () => _day = picked);
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final today = todayOnPhone(ref);
    final error = partError(_error, 'value');
    return LeaveGuard(
      unsaved: _touched,
      saving: _busy,
      child: SheetForm(
        key: const Key('reward-sheet'),
        title: context.t('cards.rewards.add_title.${widget.kind.name}'),
        text: context.t('cards.rewards.text'),
        saveLabel: context.t('common.save'),
        busy: _busy,
        onSave: _save,
        children: [
          if (_isPoints)
            NumberField(
              key: const Key('reward-value'),
              controller: _points,
              label: context.t('cards.rewards.how_many'),
              digits: 15,
              error: error,
              onChanged: (points) => _change('value', () => _value = points),
            )
          else
            AmountField(
              key: const Key('reward-value'),
              label: context.t('cards.rewards.how_much'),
              currency: widget.card.currency,
              error: error,
              onChanged: (amount) => _change('value', () => _value = amount?.amount),
            ),
          const SizedBox(height: AppSpacing.md),
          AppTextField(
            key: const Key('reward-note'),
            controller: _note,
            label: context.t('cards.rewards.note'),
            error: partError(_error, 'note'),
            maxLength: 200,
            textInputAction: TextInputAction.done,
            onChanged: (_) => _change('note', () {}),
          ),
          const SizedBox(height: AppSpacing.md),
          AppListCard(
            children: [
              PickRow(
                key: const Key('reward-day'),
                title: context.t('transactions.day'),
                value: dayName(context, _day ?? today, today),
                error: partError(_error, 'earned_on'),
                onPick: _busy ? null : _pickDay,
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.lg),
          if (_unsure case (:final failure, :final isStuck)) ...[
            UnsureNotice(
              failure,
              isStuck: isStuck,
              message: context.t(
                isStuck
                    ? 'cards.rewards.unsure.stuck'
                    : failure.code == 'idempotency_in_progress'
                    ? 'cards.rewards.unsure.running'
                    : 'cards.rewards.unsure.lost',
              ),
              lookLabel: context.t('cards.rewards.unsure.look'),
              lookPermission: 'credit_cards.view',
              // The list is on the page under this sheet.
              onLook: () => Navigator.of(context).maybePop(),
              againLabel: context.t('cards.rewards.unsure.again'),
              onAgain: _busy ? null : _saveAsNew,
            ),
            const SizedBox(height: AppSpacing.md),
          ],
          CardError(_error, fields: const ['value', 'earned_on', 'note']),
        ],
      ),
    );
  }
}
