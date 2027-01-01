import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, NumberInputFormatter;
import '../../projects/projects_feature.dart' show isolate;
import '../../transactions/transactions_feature.dart' show RecordRow, Segments;
import '../domain/shared_expense.dart';
import '../domain/split_shares.dart';

/// Who shares a cost and how: each with what their part comes to, at once.
class PeoplePart extends ConsumerWidget {
  const PeoplePart({
    super.key,
    required this.shares,
    required this.currency,
    required this.error,
    required this.checked,
    required this.isBusy,
    required this.partsShown,
    required this.onShowParts,
    required this.onChange,
    required this.onAdd,
  });

  final SplitShares shares;
  final String currency;

  /// What is missing or was refused, by the places the API speaks of.
  final ValidationFailure? error;

  /// Somebody tried to save: what is wrong is said from now on, as it stands.
  final bool checked;
  final bool isBusy;

  /// The amounts to change are on the screen, also while balances are hidden.
  final bool partsShown;
  final VoidCallback onShowParts;
  final void Function(void Function() change) onChange;
  final VoidCallback onAdd;

  String? _problem(BuildContext context, SplitPerson one) {
    final problem = checked ? shares.problemOf(one) : null;
    if (problem != null) return context.t('splits.form.missing.${problem.name}');
    final place = shares.fieldOf(one);
    final key = error?.fields.keys.where((key) => key == place || key.startsWith('$place.')).firstOrNull;
    return key == null ? null : error!.first(key);
  }

  String? _ofAll(BuildContext context) => shares.isOver
      ? context.t('splits.form.over.${shares.method.name}')
      : checked && shares.others.isEmpty
      ? context.t('splits.form.missing.people')
      : error?.first('shares');

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final problem = _ofAll(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Semantics(
          label: context.t('splits.form.how'),
          container: true,
          explicitChildNodes: true,
          child: Segments<SplitMethod>(
            choices: {
              for (final method in SplitMethod.values)
                method: (key: 'method-${method.name}', label: context.t('splits.methods.${method.name}')),
            },
            selected: shares.method,
            onChanged: (method) => onChange(() => shares.setMethod(method)),
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        AppListCard(
          children: [
            for (final one in shares.people) _person(context, ref, one),
            if (shares.isFull)
              Padding(
                padding: const EdgeInsetsDirectional.all(AppSpacing.cardPadding),
                child: Text(context.t('splits.form.full'), style: AppText.caption),
              )
            else
              AppListRow(
                key: const Key('add-person'),
                leading: const Icon(LucideIcons.userPlus, color: AppColors.primary),
                title: context.t('splits.form.add_person'),
                onTap: isBusy ? null : onAdd,
              ),
          ],
        ),
        if (problem != null)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
            child: _Wrong(problem, key: const Key('shares-error')),
          ),
      ],
    );
  }

  Widget _person(BuildContext context, WidgetRef ref, SplitPerson one) {
    final strings = context.strings;
    final contact = one.contact;
    final name = contact?.name ?? context.t('splits.you');
    final id = contact?.id ?? 'me';
    final part = shares.partOf(one);
    final taken = one.due?.taken ?? 0;
    final problem = _problem(context, one);
    final typesAmount = contact != null && shares.method == SplitMethod.exact;
    final typesPercent = contact != null && shares.method == SplitMethod.percent;
    final isHidden = typesAmount && !partsShown;
    const inset = EdgeInsetsDirectional.only(
      start: AppSpacing.cardPadding,
      end: AppSpacing.cardPadding,
      bottom: AppSpacing.md,
    );
    return Column(
      key: ValueKey('person-$id'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        RecordRow(
          leading: InitialsAvatar(name: name),
          title: name,
          lines: [
            Text(
              contact == null
                  ? context.t('splits.own_part')
                  : taken > 0
                  ? strings.t('splits.form.paid', {
                      'amount': ref.watch(moneyFormatterProvider).format(Money(taken, currency)),
                    })
                  : context.t('splits.will_owe'),
              style: AppText.caption,
            ),
            if (isHidden) Text(context.t('transactions.amount_show'), style: AppText.caption),
          ],
          onTap: isHidden ? onShowParts : null,
          amount: typesAmount && !isHidden
              ? null
              : MoneyText(
                  Money(part ?? 0, currency),
                  key: ValueKey('part-$id'),
                  sign: MoneySign.none,
                  style: part == null ? AppText.rowAmount.copyWith(color: AppColors.muted) : AppText.rowAmount,
                ),
          trailing: contact != null && taken == 0
              ? AppIconButton(
                  key: ValueKey('take-out-$id'),
                  icon: LucideIcons.x,
                  label: strings.t('splits.form.take_out', {'name': isolate(name)}),
                  onPressed: isBusy ? null : () => onChange(() => shares.remove(one)),
                )
              : null,
        ),
        if (contact == null && shares.isWithoutMe)
          Padding(
            padding: const EdgeInsetsDirectional.only(start: AppSpacing.sm, bottom: AppSpacing.xs),
            child: Align(
              alignment: AlignmentDirectional.centerStart,
              child: AppButton(
                key: const Key('count-me'),
                label: context.t('splits.form.count_me'),
                kind: AppButtonKind.text,
                expand: false,
                onPressed: () => onChange(shares.countMe),
              ),
            ),
          ),
        if (typesAmount && !isHidden)
          _InCard(
            padding: inset,
            child: AmountField(
              key: ValueKey('amount-$id'),
              label: strings.t('splits.form.part_of', {'name': isolate(name)}),
              currency: currency,
              initialAmount: one.amount,
              error: problem,
              enabled: !isBusy,
              onChanged: (amount) => onChange(() => one.amount = amount?.amount),
            ),
          )
        else if (typesPercent)
          _InCard(
            padding: inset,
            child: _PercentField(
              key: ValueKey('percent-$id'),
              label: strings.t('splits.form.percent_of', {'name': isolate(name)}),
              initial: one.percent,
              error: problem,
              enabled: !isBusy,
              onChanged: (text) => onChange(() => one.percent = text),
            ),
          )
        else if (problem != null)
          Padding(
            padding: inset,
            child: _Wrong(problem, key: ValueKey('wrong-$id')),
          ),
      ],
    );
  }
}

/// A field in a card: it has the colour of the page there, or nobody would see where it is.
class _InCard extends StatelessWidget {
  const _InCard({required this.padding, required this.child});

  final EdgeInsetsGeometry padding;
  final Widget child;

  @override
  Widget build(BuildContext context) => Padding(
    padding: padding,
    child: Theme(
      data: Theme.of(context)
          .copyWith(inputDecorationTheme: Theme.of(context).inputDecorationTheme.copyWith(fillColor: AppColors.ground)),
      child: child,
    ),
  );
}

class _Wrong extends StatelessWidget {
  const _Wrong(this.text, {super.key});

  final String text;

  @override
  Widget build(BuildContext context) => Semantics(
    liveRegion: true,
    child: Text(text, style: AppText.caption.copyWith(color: AppColors.danger)),
  );
}

/// The percentage of one of them, as it is typed.
class _PercentField extends StatefulWidget {
  const _PercentField({
    super.key,
    required this.label,
    required this.initial,
    required this.error,
    required this.enabled,
    required this.onChanged,
  });

  final String label;
  final String initial;
  final String? error;
  final bool enabled;
  final ValueChanged<String> onChanged;

  @override
  State<_PercentField> createState() => _PercentFieldState();
}

class _PercentFieldState extends State<_PercentField> {
  late final _text = TextEditingController(text: widget.initial);

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AppTextField(
    label: widget.label,
    controller: _text,
    hint: '%',
    error: widget.error,
    enabled: widget.enabled,
    leftToRight: true,
    keyboardType: const TextInputType.numberWithOptions(decimal: true),
    inputFormatters: const [NumberInputFormatter()],
    onChanged: widget.onChanged,
  );
}
