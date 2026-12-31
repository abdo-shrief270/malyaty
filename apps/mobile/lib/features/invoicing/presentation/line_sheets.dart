import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField;
import '../../projects/projects_feature.dart' show Milestone, duration, isolate;
import '../../time_tracking/time_tracking_feature.dart' show TimeEntry;
import '../../transactions/transactions_feature.dart' show OwnerGuard, RecordRow;
import '../domain/amounts.dart';
import '../domain/draft.dart';
import 'parts.dart';

Future<T?> _show<T>(BuildContext context, Widget child, {bool typed = false}) => showModalBottomSheet<T>(
  context: context,
  isScrollControlled: true,
  useSafeArea: true,
  // Dragged away it would not ask about what was typed.
  enableDrag: !typed,
  builder: (context) => OwnerGuard(
    isSheet: true,
    child: Padding(
      padding: EdgeInsetsDirectional.only(
        // One that is not dragged has no handle over its title.
        top: typed ? AppSpacing.xl : 0,
        bottom: MediaQuery.viewInsetsOf(context).bottom,
      ),
      child: child,
    ),
  ),
);

/// The frame of a sheet: a title, what scrolls and what stays under it.
class _Frame extends StatelessWidget {
  const _Frame({required this.title, this.about, required this.children, this.bottom});

  final String title;
  final String? about;
  final List<Widget> children;
  final Widget? bottom;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.gutter, 0, AppSpacing.gutter, AppSpacing.lg),
    child: Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Flexible(
          child: SingleChildScrollView(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Semantics(header: true, child: Text(title, style: AppText.sectionTitle)),
                if (about != null) Text(about!, style: AppText.body.copyWith(color: AppColors.muted)),
                const SizedBox(height: AppSpacing.md),
                ...children,
              ],
            ),
          ),
        ),
        if (bottom != null) ...[const SizedBox(height: AppSpacing.md), bottom!],
      ],
    ),
  );
}

// ---------------------------------------------------------------------------------------------------------------
// One line

/// What became of a line: as it is now, or null when it was removed.
typedef EditedLine = ({DraftLine? line});

/// Opens [line], the [number]th of the invoice, or a new one. Null when it was left as it was.
Future<EditedLine?> editLine(
  BuildContext context, {
  required DraftLine line,
  required int number,
  required String currency,
  required bool isNew,
  String? problem,
}) => _show(
  context,
  _LineSheet(line: line, number: number, currency: currency, isNew: isNew, problem: problem),
  typed: true,
);

class _LineSheet extends StatefulWidget {
  const _LineSheet({
    required this.line,
    required this.number,
    required this.currency,
    required this.isNew,
    required this.problem,
  });

  final DraftLine line;
  final int number;
  final String currency;
  final bool isNew;

  /// What the API said about it.
  final String? problem;

  @override
  State<_LineSheet> createState() => _LineSheetState();
}

class _LineSheetState extends State<_LineSheet> {
  late final _description = TextEditingController(text: widget.line.description);
  late final _quantity = TextEditingController(text: widget.line.quantity);
  late int? _price = widget.line.price;

  /// Something that is typed in as the price and is none.
  bool _priceIsWrong = false;

  /// Something is said once it was tried, and about one that was incomplete already.
  late bool _checked = !widget.isNew && !widget.line.isComplete;

  @override
  void dispose() {
    _description.dispose();
    _quantity.dispose();
    super.dispose();
  }

  DraftLine get _line => DraftLine(
    description: _description.text,
    quantity: _quantity.text.trim(),
    price: _price,
    milestoneId: widget.line.milestoneId,
    timeEntryIds: widget.line.timeEntryIds,
  );

  bool get _isChanged =>
      _priceIsWrong ||
      _description.text != widget.line.description ||
      _quantity.text != widget.line.quantity ||
      _price != widget.line.price;

  String? _descriptionProblem() => switch (linesOf(_description.text).length) {
    0 => context.t('invoices.form.missing.description'),
    > 2 => context.t('invoices.form.missing.two_lines'),
    _ => null,
  };

  String? _priceProblem() {
    if (_price == null) return context.t('invoices.form.missing.price');
    return readQuantity(_quantity.text) != null && _line.amount == null
        ? context.t('invoices.form.missing.large')
        : null;
  }

  void _done() {
    if (!_line.isComplete) return setState(() => _checked = true);
    final hundredths = readQuantity(_quantity.text)!;
    closePage<EditedLine>(context, (
      line: DraftLine(
        description: tidyLines(_description.text),
        quantity: quantityText(hundredths),
        price: _price,
        milestoneId: widget.line.milestoneId,
        timeEntryIds: widget.line.timeEntryIds,
      ),
    ));
  }

  @override
  Widget build(BuildContext context) {
    final line = widget.line;
    final amount = _line.amount;
    final quantity = AppTextField(
      key: const Key('line-quantity'),
      controller: _quantity,
      label: context.t('invoices.form.quantity'),
      keyboardType: const TextInputType.numberWithOptions(decimal: true),
      inputFormatters: [LengthLimitingTextInputFormatter(13)],
      leftToRight: true,
      error: _checked && readQuantity(_quantity.text) == null ? context.t('invoices.form.missing.quantity') : null,
      onChanged: (_) => setState(() {}),
    );
    final price = AmountField(
      key: const Key('line-price'),
      label: context.t(line.isTime ? 'invoices.form.hour_price' : 'invoices.form.price'),
      currency: widget.currency,
      initialAmount: _price,
      error: _checked ? _priceProblem() : null,
      onChanged: (money) => setState(() {
        _price = money?.amount;
        _priceIsWrong = money == null;
      }),
    );
    return LeaveGuard(
      unsaved: _isChanged,
      saving: false,
      child: _Frame(
        title: context.t('invoices.form.line', {'number': widget.number}),
        about: line.milestoneId != null
            ? context.t('invoices.form.from_stage')
            : line.isTime
            ? context.strings.counted('invoices.form.from_time', line.timeEntryIds.length)
            : null,
        bottom: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          mainAxisSize: MainAxisSize.min,
          children: [
            Row(
              children: [
                Expanded(child: Text(context.t('invoices.form.amount'), style: AppText.body)),
                if (amount != null)
                  Expanded(
                    child: Align(
                      alignment: AlignmentDirectional.centerEnd,
                      child: MoneyText(
                        Money(amount, widget.currency),
                        key: const Key('line-amount'),
                        sign: MoneySign.none,
                        style: AppText.rowAmount,
                      ),
                    ),
                  ),
              ],
            ),
            const SizedBox(height: AppSpacing.md),
            Row(
              spacing: AppSpacing.sm,
              children: [
                if (!widget.isNew)
                  Expanded(
                    child: AppButton(
                      key: const Key('line-remove'),
                      label: context.t('invoices.form.remove'),
                      kind: AppButtonKind.danger,
                      onPressed: () => closePage<EditedLine>(context, (line: null)),
                    ),
                  ),
                Expanded(
                  child: AppButton(
                    key: const Key('line-done'),
                    label: context.t('invoices.form.done'),
                    onPressed: _done,
                  ),
                ),
              ],
            ),
          ],
        ),
        children: [
          if (widget.problem case final problem?)
            Padding(
              padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
              child: Text(problem, style: AppText.body.copyWith(color: AppColors.danger)),
            ),
          LongField(
            key: const Key('line-description'),
            controller: _description,
            label: context.t('invoices.form.description'),
            maxLength: maxLineDescription,
            autofocus: widget.isNew,
            error: _checked ? _descriptionProblem() : null,
            onChanged: (_) => setState(() {}),
          ),
          const SizedBox(height: AppSpacing.md),
          if (line.isTime) ...[
            // The API counts the hours itself.
            Text(
              '${context.t('invoices.form.quantity')}: \u2066${line.quantity}\u2069',
              key: const Key('line-hours'),
              style: AppText.body,
            ),
            const SizedBox(height: AppSpacing.md),
            price,
          ] else
            LayoutBuilder(
              builder: (context, constraints) {
                if (constraints.maxWidth / MediaQuery.textScalerOf(context).scale(1) < 280) {
                  return Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      quantity,
                      const SizedBox(height: AppSpacing.md),
                      price,
                    ],
                  );
                }
                return Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  spacing: AppSpacing.md,
                  children: [
                    Expanded(flex: 2, child: quantity),
                    Expanded(flex: 3, child: price),
                  ],
                );
              },
            ),
        ],
      ),
    );
  }
}

// ---------------------------------------------------------------------------------------------------------------
// The work of the project

/// Chooses a stage of the project to put on the invoice.
Future<Milestone?> chooseStage(BuildContext context, List<Milestone> stages) => _show(
  context,
  Builder(
    builder: (context) => _Frame(
      title: context.t('invoices.stages.title'),
      about: context.t(stages.isEmpty ? 'invoices.stages.none' : 'invoices.stages.text'),
      children: [
        if (stages.isNotEmpty)
          AppListCard(
            children: [
              for (final stage in stages)
                RecordRow(
                  key: ValueKey('stage-${stage.id}'),
                  title: stage.title,
                  lines: [
                    if (stage.dueOn case final day?) Text(formatIsoDay(context.strings, day), style: AppText.caption),
                  ],
                  amount: MoneyText(stage.amount, sign: MoneySign.none),
                  onTap: () => closePage(context, stage),
                ),
            ],
          ),
      ],
    ),
  ),
);

/// Chooses the hours that go on one line. All of [entries] (the oldest first) are chosen at first: that is what most
/// people want. When there are more than the invoice still takes ([room]), the oldest are.
Future<List<TimeEntry>?> chooseHours(BuildContext context, List<TimeEntry> entries, {required int room}) =>
    _show(context, _HoursSheet(entries: entries, room: room));

class _HoursSheet extends ConsumerStatefulWidget {
  const _HoursSheet({required this.entries, required this.room});

  final List<TimeEntry> entries;
  final int room;

  @override
  ConsumerState<_HoursSheet> createState() => _HoursSheetState();
}

class _HoursSheetState extends ConsumerState<_HoursSheet> {
  late final _chosen = {for (final entry in widget.entries.take(widget.room)) entry.id};

  void _toggle(String id) => setState(() => _chosen.remove(id) || _chosen.add(id));

  @override
  Widget build(BuildContext context) {
    final strings = context.strings;
    final (entries, room) = (widget.entries, widget.room);
    final chosen = [
      for (final entry in entries)
        if (_chosen.contains(entry.id)) entry,
    ];
    final isLimited = entries.length > room;
    final isTooMany = chosen.length > room;
    final hasAll = chosen.length == entries.length;
    final me = ref.watch(currentUserProvider)?.id;
    if (entries.isEmpty) {
      return _Frame(
        title: context.t('invoices.hours.title'),
        about: context.t('invoices.hours.none'),
        children: const [],
      );
    }
    return SizedBox(
      height: MediaQuery.sizeOf(context).height * 0.85,
      child: Padding(
        padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.gutter, 0, AppSpacing.gutter, AppSpacing.lg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Semantics(header: true, child: Text(context.t('invoices.hours.title'), style: AppText.sectionTitle)),
            Text(context.t('invoices.hours.text'), style: AppText.body.copyWith(color: AppColors.muted)),
            const SizedBox(height: AppSpacing.sm),
            if (isLimited)
              Text(
                context.t(isTooMany ? 'invoices.hours.too_many' : 'invoices.hours.limit'),
                key: const Key('hours-limit'),
                style: AppText.body.copyWith(color: isTooMany ? AppColors.danger : AppColors.ink),
              )
            else if (entries.length > 1)
              MergeSemantics(
                child: AppListRow(
                  key: const Key('hours-all'),
                  title: context.t('invoices.hours.all'),
                  trailing: Checkbox(value: hasAll, onChanged: (_) => _all(hasAll)),
                  onTap: () => _all(hasAll),
                ),
              ),
            Expanded(
              // It can be a thousand of them.
              child: ListView.separated(
                itemCount: entries.length,
                separatorBuilder: (_, _) => const Divider(height: 1, color: AppColors.line),
                itemBuilder: (context, at) {
                  final entry = entries[at];
                  return MergeSemantics(
                    child: AppListRow(
                      key: ValueKey('hours-${entry.id}'),
                      title: entry.note ?? context.t('invoices.hours.no_note'),
                      caption: [
                        formatIsoDay(strings, entry.workedOn),
                        duration(strings, entry.minutes),
                        if (entry.user.id != me) isolate(entry.user.name),
                      ].join(' · '),
                      trailing: Checkbox(value: _chosen.contains(entry.id), onChanged: (_) => _toggle(entry.id)),
                      onTap: () => _toggle(entry.id),
                    ),
                  );
                },
              ),
            ),
            const SizedBox(height: AppSpacing.md),
            AppButton(
              key: const Key('hours-add'),
              label: context.t('invoices.hours.add', {
                'time': duration(strings, chosen.fold(0, (sum, entry) => sum + entry.minutes)),
              }),
              icon: LucideIcons.plus,
              onPressed: chosen.isEmpty || isTooMany ? null : () => closePage(context, chosen),
            ),
          ],
        ),
      ),
    );
  }

  void _all(bool hasAll) => setState(() {
    _chosen.clear();
    if (!hasAll) _chosen.addAll(widget.entries.map((entry) => entry.id));
  });
}
