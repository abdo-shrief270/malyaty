import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/scheduled_item.dart';
import 'plan_parts.dart';

/// Every payment of a loan, of instalments or of a gam'eya before it is saved, as the API worked them out: of a loan what
/// pays it off and what is interest, of a gam'eya the turn.
class PlanPayments extends ConsumerStatefulWidget {
  const PlanPayments({
    super.key,
    required this.payments,
    required this.refusal,
    required this.kind,
    required this.isLent,
    required this.price,
  });

  /// Null while the form is not filled in, or nobody could say.
  final PlanPreview? payments;

  /// Why there are no payments with these terms.
  final String? refusal;
  final ScheduledKind kind;
  final bool isLent;

  /// What it would cost at once: what is paid above that is said.
  final Money? price;

  @override
  ConsumerState<PlanPayments> createState() => _PlanPaymentsState();
}

class _PlanPaymentsState extends ConsumerState<PlanPayments> {
  /// How many stand there before somebody asks for all.
  static const _few = 6;

  bool _all = false;

  bool get _isLoan => widget.kind == ScheduledKind.loan;
  bool _isTurn(PlannedPayment one) => widget.kind == ScheduledKind.gameya && one.isIncoming;

  @override
  Widget build(BuildContext context) {
    final plan = widget.payments;
    return Column(
      key: const Key('plan-payments'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('scheduled.plan.preview.title')),
        const SizedBox(height: AppSpacing.sm),
        if (widget.refusal case final refusal?)
          Semantics(
            liveRegion: true,
            child: NoticeCard(key: const Key('plan-refusal'), icon: LucideIcons.triangleAlert, message: refusal),
          )
        else if (plan == null)
          Text(
            context.t('scheduled.plan.preview.empty'),
            key: const Key('plan-waits'),
            style: AppText.body.copyWith(color: AppColors.muted),
          )
        else
          ..._payments(context, plan),
      ],
    );
  }

  List<Widget> _payments(BuildContext context, PlanPreview plan) {
    final strings = context.strings;
    final rows = plan.payments;
    final folds = rows.length > _few + 1;
    final shown = _all || !folds ? rows : rows.sublist(0, _few);
    // The API names the first 60.
    final isCut = shown.length == rows.length && rows.where((one) => !_isTurn(one)).length < plan.count;
    return [
      Semantics(
        liveRegion: true,
        child: FactsCard(key: const Key('plan-sums'), children: _sums(context, plan)),
      ),
      const SizedBox(height: AppSpacing.md),
      AppListCard(
        children: [for (final one in shown) _Payment(one, isTurn: _isTurn(one), parts: _partsOf(context, one))],
      ),
      if (folds)
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: AppButton(
            key: const Key('plan-all'),
            label: strings.t(_all ? 'scheduled.plan.preview.fewer' : 'scheduled.plan.preview.all'),
            kind: AppButtonKind.text,
            expand: false,
            onPressed: () => setState(() => _all = !_all),
          ),
        ),
      if (plan.lastOn case final last? when isCut)
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
          child: Text(
            strings.t('scheduled.plan.preview.until', {'count': plan.count, 'date': formatIsoDay(strings, last)}),
            style: AppText.caption,
          ),
        ),
    ];
  }

  List<Widget> _sums(BuildContext context, PlanPreview plan) {
    final strings = context.strings;
    final format = ref.watch(moneyFormatterProvider).format;
    final above = switch (widget.price) {
      final price? => plan.total.amount - plan.extra.amount - price.amount,
      null => 0,
    };
    final turn = plan.payments.where(_isTurn).firstOrNull;
    Widget sum(String key, String value) =>
        Fact(strings.t('scheduled.plan.preview.$key'), value, key: ValueKey('sum-$key'));
    return [
      sum(
        widget.kind == ScheduledKind.gameya
            ? 'total_gameya'
            : _isLoan && widget.isLent
            ? 'total_inflow'
            : 'total_outflow',
        format(plan.total),
      ),
      if (plan.extra.amount > 0) sum(_isLoan ? 'interest' : 'fee', format(plan.extra)),
      // A few left over from dividing are no surcharge.
      if (above > 0 && above >= plan.payments.length) sum('above', format(Money(above, plan.total.currency))),
      if (plan.payout case final payout?)
        sum(
          'payout',
          turn == null
              ? format(payout)
              : strings.t('scheduled.plan.preview.payout_on', {
                  'amount': format(payout),
                  'date': formatIsoDay(strings, turn.dueOn),
                }),
        ),
    ];
  }

  String? _partsOf(BuildContext context, PlannedPayment one) {
    final (principal, interest) = (one.principal, one.interest);
    if (principal == null || interest == null || interest.amount == 0) return null;
    final format = ref.watch(moneyFormatterProvider).format;
    return context.t(_isLoan ? 'scheduled.plan.parts.loan' : 'scheduled.plan.parts.fee', {
      'principal': format(principal),
      'interest': format(interest),
    });
  }
}

class _Payment extends StatelessWidget {
  const _Payment(this.payment, {required this.isTurn, required this.parts});

  final PlannedPayment payment;
  final bool isTurn;
  final String? parts;

  @override
  Widget build(BuildContext context) => MergeSemantics(
    child: Padding(
      key: ValueKey('payment-${payment.number}${isTurn ? '-turn' : ''}'),
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
      child: SizedBox(
        width: double.infinity,
        child: Wrap(
          alignment: WrapAlignment.spaceBetween,
          crossAxisAlignment: WrapCrossAlignment.center,
          spacing: AppSpacing.md,
          children: [
            Text(
              isTurn
                  ? '${context.t('scheduled.plan.preview.turn')} · ${formatIsoDay(context.strings, payment.dueOn)}'
                  : '${payment.number} · ${formatIsoDay(context.strings, payment.dueOn)}',
              style: AppText.body,
            ),
            MoneyText(
              payment.amount,
              style: AppText.rowAmount,
              sign: payment.isIncoming ? MoneySign.incoming : MoneySign.none,
            ),
            if (parts != null) Text(parts!, style: AppText.caption),
          ],
        ),
      ),
    ),
  );
}
