import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryIcon;
import '../../contacts/contacts_feature.dart' show Due, openDue, settleDue;
import '../../people_ledger/people_ledger_feature.dart' show ErrorLine, FactRow;
import '../../projects/projects_feature.dart' show ChosenMark, Loaded, isolate, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show EyeAction, Loading, OfflineNotice, OwnerGuard, RecordRow, isLost, openTransaction;
import '../domain/shared_expense.dart';
import 'parts.dart';
import 'split_form_screen.dart';
import 'splits_providers.dart';

/// Opens the shared cost [id]. It needs `shared_expenses.view`, `transactions.view` and `dues.view`.
Future<void> openSplit(BuildContext context, String id) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: SplitScreen(id: id)),
  ),
);

/// One shared cost: what was paid, what comes back, and how each of the others stands. What a person may do comes from
/// `can`.
class SplitScreen extends ConsumerStatefulWidget {
  const SplitScreen({super.key, required this.id});

  final String id;

  @override
  ConsumerState<SplitScreen> createState() => _SplitScreenState();
}

class _SplitScreenState extends ConsumerState<SplitScreen> {
  bool _busy = false;
  Object? _error;

  /// The split while it is taken away: it stays on the screen until the screen is closed.
  SharedExpense? _leaving;

  SplitLoader get _loader => ref.read(splitLoaderProvider(widget.id).notifier);

  Future<void> _remove(SharedExpense split) async {
    final both = await showAppSheet<bool>(
      context,
      title: context.t('splits.remove.title'),
      builder: (_) => OwnerGuard(isSheet: true, child: _RemoveSheet(offersExpense: split.canCancelExpense)),
    );
    if (both == null || !mounted) return;
    setState(() {
      _busy = true;
      _error = null;
      _leaving = split;
    });
    // The answer may come after the user left the page or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    final done = context.t(both ? 'splits.remove.done_both' : 'splits.remove.done');
    ApiFailure? failure;
    try {
      await ref.read(splitsChangesProvider.notifier).delete(split.id, withExpense: both);
    } on ApiFailure catch (caught) {
      failure = caught;
      if (isLost(caught) && mounted) {
        await _loader.look();
        // It is gone: it was done, and only the answer was lost.
        if (mounted && ref.read(splitProvider(widget.id)).error is NotFoundFailure) failure = null;
      }
    }
    if (container.read(workOwnerProvider) != owner) return;
    if (!mounted || !isPageOpen(context)) {
      if (failure is UnauthenticatedFailure) return;
      messages.say(failure == null ? done : splitFailureMessage(messages.strings, failure, isWrite: true));
      return;
    }
    setState(() {
      _busy = false;
      _error = failure;
      if (failure != null) _leaving = null;
    });
    if (failure != null) return;
    messages.say(done);
    closePage(context);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(splitProvider(widget.id), (before, now) {
      // Taken away by somebody else: the lists behind this screen still name it.
      if (now.error is NotFoundFailure && before?.error is! NotFoundFailure) {
        // Not while the providers are at it: the same answer may be loading the lists again right now.
        scheduleMicrotask(() {
          // Every list was told when it was taken away here.
          if (mounted && ref.read(splitsChangesProvider)?.goneId != widget.id) {
            ref.read(splitsChangesProvider.notifier).gone(widget.id);
          }
        });
      }
    });
    final now = ref.watch(splitProvider(widget.id));
    final loaded = _leaving == null ? now : AsyncData((value: _leaving!, stale: false));
    void retry() => ref.invalidate(splitLoaderProvider(widget.id));
    return AppPage(
      title: loaded.value?.value.title ?? context.t('splits.title'),
      onRefresh: () => _loader.refresh(),
      actions: [if (loaded.hasValue) const EyeAction()],
      children: [
        if (loaded.error is NotFoundFailure && !loaded.hasValue)
          ErrorState(message: context.t('splits.gone'))
        else
          Loading<Loaded<SharedExpense>>(
            value: loaded,
            onRetry: retry,
            builder: (context, loaded) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (loaded.stale) OfflineNotice(onRetry: retry),
                ..._content(context, loaded.value),
              ],
            ),
          ),
      ],
    );
  }

  List<Widget> _content(BuildContext context, SharedExpense split) {
    final strings = context.strings;
    Widget figure(String key, Money money) => FactRow(
      key: ValueKey('split-$key'),
      label: context.t('splits.$key'),
      value: MoneyText(money, sign: MoneySign.none),
    );
    return [
      Text(context.t('splits.still_owed'), style: AppText.heroLabel),
      MoneyText(split.stillOwed, key: const Key('split-open'), sign: MoneySign.none, style: AppText.heroFigure),
      if (split.isSettled) StatusText(context.t('splits.settled'), color: AppColors.positive),
      const SectionGap(),
      SectionTitle(title: context.t('splits.form.people')),
      const SizedBox(height: AppSpacing.sm),
      AppListCard(
        children: [
          for (final share in split.shares)
            _ShareRow(
              share,
              key: ValueKey('share-${share.contact?.id ?? 'me'}'),
              due: split.dueOf(share),
              isBusy: _busy,
            ),
        ],
      ),
      const SectionGap(),
      AppListCard(
        children: [
          figure('paid', split.total),
          figure('own', split.ownPart),
          figure('back', split.othersPart),
          FactRow.words(
            key: const Key('split-transaction'),
            label: context.t('splits.form.from'),
            text: split.account.name,
            onTap: () => openTransaction(context, split.transactionId),
          ),
          FactRow.words(label: context.t('people.lend.day'), text: formatIsoDay(strings, split.day)),
          if (split.category case (id: _, :final name, :final icon, :final color))
            FactRow(
              label: context.t('splits.form.category'),
              value: Row(
                mainAxisSize: MainAxisSize.min,
                spacing: AppSpacing.sm,
                children: [
                  CategoryIcon(icon: icon, color: color, size: 28),
                  Flexible(child: Text(name, style: AppText.body)),
                ],
              ),
            ),
          if (split.dueOn case final day?)
            FactRow.words(label: context.t('people.lend.due'), text: formatIsoDay(strings, day)),
          if (split.group case final group?) FactRow.words(label: context.t('splits.group'), text: group),
        ],
      ),
      const SectionGap(),
      ErrorLine(_error == null ? null : splitFailureMessage(strings, _error!, isWrite: true)),
      if (split.canUpdate)
        AppButton(
          key: const Key('split-edit'),
          label: context.t('splits.edit'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.pencil,
          onPressed: _busy ? null : () => changeSplit(context, split),
        ),
      if (split.canDelete) ...[
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('split-remove'),
          label: context.t('splits.remove.action'),
          kind: AppButtonKind.danger,
          icon: LucideIcons.trash2,
          loading: _busy,
          onPressed: () => _remove(split),
        ),
      ],
      // `can.delete` is false for want of the right, or because something is paid of it: only the second needs a word.
      if (split.canUpdate && !split.canDelete && split.hasPayments)
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.md, start: AppSpacing.xs),
          child: Text(context.t('splits.remove.not'), key: const Key('split-why-not'), style: AppText.caption),
        ),
    ];
  }
}

/// One part: who, how much of it is left, and "Paid back" for whoever may record that.
class _ShareRow extends ConsumerWidget {
  const _ShareRow(this.share, {super.key, required this.due, required this.isBusy});

  final Share share;

  /// Null for the own part.
  final Due? due;
  final bool isBusy;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final format = ref.watch(moneyFormatterProvider).format;
    final name = share.contact?.name ?? context.t('splits.you');
    final row = RecordRow(
      leading: InitialsAvatar(name: name),
      title: name,
      onTap: due == null ? null : () => openDue(context, due!.id),
      amount: MoneyText(share.amount, sign: MoneySign.none),
      lines: [
        if (share.due case final owed?) ...[
          if (owed.isSettled)
            StatusText(context.t('splits.settled'), color: AppColors.positive)
          else ...[
            Text(
              owed.settled.amount == 0
                  ? context.t('splits.owes')
                  : strings.t('splits.left', {'left': format(owed.remaining), 'amount': format(share.amount)}),
              style: AppText.caption,
            ),
            if (owed.isOverdue) StatusText(context.t('splits.late')),
            if (owed.waiting.amount != 0) StatusText(strings.t('splits.waiting_of', {'amount': format(owed.waiting)})),
          ],
        ] else
          Text(context.t('splits.own_part'), style: AppText.caption),
      ],
    );
    final mayPay = ref.watch(canProvider('dues.update')) && ref.watch(canProvider('transactions.create'));
    if (due == null || !mayPay || share.due!.isSettled || due!.left.amount <= 0) return row;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        row,
        Padding(
          // Under the name: after the avatar.
          padding: const EdgeInsetsDirectional.only(start: AppSpacing.sm + 40 + AppSpacing.md, bottom: AppSpacing.xs),
          child: Semantics(
            label: strings.t('splits.pay_of', {'name': isolate(name)}),
            excludeSemantics: true,
            button: true,
            child: AppButton(
              key: ValueKey('share-pay-${share.contact!.id}'),
              label: context.t('splits.pay'),
              kind: AppButtonKind.text,
              expand: false,
              onPressed: isBusy ? null : () => settleDue(context, due!),
            ),
          ),
        ),
      ],
    );
  }
}

/// Asks whether to take a split away, and what becomes of the expense where both can go. Answers whether both do.
class _RemoveSheet extends StatefulWidget {
  const _RemoveSheet({required this.offersExpense});

  final bool offersExpense;

  @override
  State<_RemoveSheet> createState() => _RemoveSheetState();
}

class _RemoveSheetState extends State<_RemoveSheet> {
  bool _both = false;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    mainAxisSize: MainAxisSize.min,
    children: [
      Text(context.t('splits.remove.text'), style: AppText.body),
      const SectionGap(),
      if (widget.offersExpense) ...[
        Text(context.t('splits.remove.expense'), style: AppText.rowTitle),
        const SizedBox(height: AppSpacing.sm),
        AppListCard(
          children: [
            for (final both in const [false, true])
              Semantics(
                inMutuallyExclusiveGroup: true,
                selected: both == _both,
                child: AppListRow(
                  key: Key(both ? 'remove-both' : 'remove-split'),
                  title: context.t(both ? 'splits.remove.both' : 'splits.remove.split'),
                  trailing: both == _both ? const ChosenMark() : null,
                  onTap: () => setState(() => _both = both),
                ),
              ),
          ],
        ),
        const SectionGap(),
      ],
      AppButton(
        key: const Key('remove-confirm'),
        label: context.t('splits.remove.action'),
        kind: AppButtonKind.danger,
        onPressed: () => Navigator.of(context).pop(_both),
      ),
      const SizedBox(height: AppSpacing.sm),
      AppButton(
        label: context.t('dues.cancel_no'),
        kind: AppButtonKind.text,
        onPressed: () => Navigator.of(context).pop(),
      ),
    ],
  );
}
