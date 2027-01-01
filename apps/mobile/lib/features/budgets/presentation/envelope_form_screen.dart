import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider;
import '../../projects/projects_feature.dart'
    show Loaded, WorkError, WorkTried, isolate, leftWorkMessage, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show Loading, OwnerGuard, isLost, maxEntryAmount, partError;
import '../domain/budget.dart';
import 'budgets_providers.dart';
import 'parts.dart';

/// Opens the form that puts more money in the envelope of [category] for [month]. It needs `budgets.update`.
Future<void> addToEnvelope(BuildContext context, {required String month, required PlanCategory category}) =>
    Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => OwnerGuard(
          child: _EnvelopeForm(month: month, category: category),
        ),
      ),
    );

class _EnvelopeForm extends ConsumerStatefulWidget {
  const _EnvelopeForm({required this.month, required this.category});

  final String month;
  final PlanCategory category;

  @override
  ConsumerState<_EnvelopeForm> createState() => _EnvelopeFormState();
}

class _EnvelopeFormState extends ConsumerState<_EnvelopeForm> {
  Money? _amount;
  bool _unreadable = false;
  bool _busy = false;
  Object? _error;

  /// The key of why nothing was sent, where it is no answer of the API.
  String? _problem;

  /// The last try, while nobody knows whether it was saved: it must not be added a second time.
  ({Money from, Money wanted, Money more})? _tried;

  /// The plan of the month as the phone knows it, without the envelope when it is gone.
  ({EnvelopeMonth month, Envelope envelope})? _in(MonthPlan? plan) {
    final month = plan?.envelopes;
    final envelope = month?.envelopes.where((envelope) => envelope.category.id == widget.category.id).firstOrNull;
    return envelope == null ? null : (month: month!, envelope: envelope);
  }

  Future<void> _save() async {
    if (_busy) return;
    final problem = amountProblem(context.strings, _amount);
    if (problem != null) return setState(() => _error = localValidation({'amount': problem}));
    final more = _amount!;
    setState(() {
      _busy = true;
      _error = null;
      _problem = null;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final writes = ref.read(budgetChangesProvider.notifier);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    void done() {
      if (!isHere()) return;
      messages.say(messages.strings.t('budgets.envelopes.added', {'name': isolate(widget.category.name)}));
      if (mounted) closePage<void>(context);
    }

    void stop(String key) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere()) messages.say(messages.strings.t(key));
        return;
      }
      setState(() {
        _busy = false;
        _problem = key;
      });
    }

    // What goes in is the whole amount of the month, and somebody else may have added to it meanwhile.
    final plan = await planNow(container, widget.month);
    if (!isHere()) return;
    if (plan == null) return stop('budgets.envelopes.not_read');
    final there = _in(plan)?.envelope.usage.amount;
    final tried = _tried;
    _tried = null;
    // Every page shows what there is now.
    if (there == null || (tried != null && there != tried.from)) writes.reload();
    if (there == null) return stop('budgets.error.mode');
    if (tried != null && there != tried.from) {
      // The try that got no answer was saved after all, or nobody can tell.
      return there == tried.wanted && more == tried.more ? done() : stop('budgets.envelopes.changed');
    }
    final wanted = Money(there.amount + more.amount, there.currency);
    if (wanted.amount > maxEntryAmount) {
      if (mounted) {
        setState(() {
          _busy = false;
          _error = localValidation({'amount': context.t('amount.too_large')});
        });
      }
      return;
    }
    try {
      await writes.fillEnvelopes(widget.month, [
        {'category_id': widget.category.id, 'amount': wanted.toJson()},
      ]);
      done();
    } on ApiFailure catch (failure) {
      if (isLost(failure) && isHere()) {
        final now = _in(await planNow(container, widget.month))?.envelope.usage.amount;
        if (now == wanted) return done();
        _tried = (from: there, wanted: wanted, more: more);
      }
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(leftWorkMessage(messages.strings, failure, tried: WorkTried.save, codes: budgetCodes));
        }
        return;
      }
      setState(() {
        _busy = false;
        _error = failure;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final loaded = ref.watch(monthPlanProvider(widget.month));
    final now = _in(loaded.value?.value);
    final error = _error;
    return LeaveGuard(
      unsaved: _amount != null || _unreadable,
      saving: _busy,
      child: AppPage(
        title: context.t('budgets.envelopes.add_to', {'name': isolate(widget.category.name)}),
        bottom: now == null
            ? null
            : Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (_problem case final problem?)
                    FormProblem(context.t(problem))
                  else if (error is ApiFailure && isLost(error))
                    UnsureLine(context.t('budgets.unsure'))
                  else
                    WorkError(error, fields: const ['amount', 'envelopes'], tried: WorkTried.save, codes: budgetCodes),
                  AppButton(
                    key: const Key('envelope-save'),
                    label: context.t('budgets.envelopes.add'),
                    loading: _busy,
                    onPressed: _save,
                  ),
                ],
              ),
        children: [
          Loading<Loaded<MonthPlan>>(
            value: loaded,
            onRetry: () => ref.invalidate(monthLoaderProvider(widget.month)),
            // Somebody else took it out, or the workspace plans in another way now.
            builder: (context, _) =>
                now == null ? EmptyState(message: context.t('budgets.error.mode')) : _form(context, now),
          ),
        ],
      ),
    );
  }

  Widget _form(BuildContext context, ({EnvelopeMonth month, Envelope envelope}) now) {
    final format = ref.watch(moneyFormatterProvider).format;
    final (:month, :envelope) = now;
    final after = Money(month.toAllot.amount - (_amount?.amount ?? 0), month.toAllot.currency);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          context.t('budgets.envelopes.in_it', {
            'amount': format(envelope.usage.amount),
            'month': planMonth(context.strings, widget.month),
          }),
          style: AppText.body.copyWith(color: AppColors.muted),
        ),
        const SectionGap(),
        AmountField(
          key: const Key('envelope-amount'),
          label: context.t('budgets.envelopes.how_much'),
          currency: after.currency,
          autofocus: true,
          error: partError(_error, 'amount') ?? partError(_error, 'envelopes'),
          onUnreadable: (unreadable) => _unreadable = unreadable,
          onChanged: (amount) => setState(() {
            _amount = amount;
            _error = withoutFields(_error, const {'amount', 'envelopes'});
          }),
          textInputAction: TextInputAction.done,
        ),
        const SizedBox(height: AppSpacing.md),
        Semantics(
          liveRegion: true,
          child: Text(
            after.isNegative
                ? context.t('budgets.envelopes.more_than_there', {'amount': format(positive(after))})
                : context.t('budgets.envelopes.then_left', {'amount': format(after)}),
            key: const Key('envelope-after'),
            style: AppText.body.copyWith(color: after.isNegative ? AppColors.attention : AppColors.muted),
          ),
        ),
      ],
    );
  }
}
