import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryIcon;
import '../../currency/currency_feature.dart' show isoDay;
import '../domain/transaction.dart';
import 'transactions_providers.dart';

/// How long the typing pauses before the API is asked.
const searchPause = Duration(milliseconds: 300);

/// Today on the phone, `YYYY-MM-DD`: what the calendar marks and the headings call today. What is recorded without a day
/// gets today of the workspace from the API.
String todayOnPhone(WidgetRef ref) => isoDay(ref.watch(clockProvider)().toLocal());

// ---------------------------------------------------------------------------------------------------------------
// Whose screen it is

/// Around a screen or a sheet about one workspace: it closes when the user or the workspace changes, so that nothing of
/// one is shown or sent in the next.
class OwnerGuard extends ConsumerStatefulWidget {
  const OwnerGuard({super.key, required this.child, this.isSheet = false});

  final Widget child;

  /// A sheet closes alone, without an answer. A screen closes with everything that was opened on the way to it.
  final bool isSheet;

  @override
  ConsumerState<OwnerGuard> createState() => _OwnerGuardState();
}

class _OwnerGuardState extends ConsumerState<OwnerGuard> {
  late final String _owner = ref.read(transactionsOwnerProvider);
  bool _left = false;

  void _leave() {
    if (_left) return;
    _left = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      final route = ModalRoute.of(context);
      if (route == null || !route.isActive) return;
      final navigator = Navigator.of(context);
      widget.isSheet ? navigator.removeRoute(route) : navigator.popUntil((route) => route.isFirst);
    });
  }

  @override
  Widget build(BuildContext context) {
    // That stays so after a switch back: what was typed here is gone by then.
    if (ref.watch(transactionsOwnerProvider) != _owner) _leave();
    return switch ((_left, widget.isSheet)) {
      (false, _) => widget.child,
      (true, true) => const SizedBox.shrink(),
      (true, false) => const Scaffold(body: SizedBox.shrink()),
    };
  }
}

// ---------------------------------------------------------------------------------------------------------------
// Failures

/// What was tried when something failed: a lost answer means something else for each.
enum Tried { load, record, addTemplate, change }

/// Whether nobody knows what became of the write that ended with [error].
bool isLost(Object error) => error is NetworkFailure || (error is ServerFailure && error.status != 503);

/// The sentence for the refusal [code], the same whether one transaction was refused or one of many. Null for a code
/// whose message from the API says more, such as why another record needs the transaction.
String? refusalMessage(AppStrings strings, String code) => switch (code) {
  'transaction_is_void' => strings.t('transactions.error.cancelled'),
  'transaction_needs_approval' => strings.t('transactions.error.needs_approval'),
  'transaction_not_a_draft' => strings.t('transactions.error.not_a_draft'),
  'transaction_wrong_status' => strings.t('transactions.error.wrong_status'),
  'transaction_is_split' => strings.t('transactions.error.is_split'),
  'transfer_has_no_category' => strings.t('transactions.error.no_category'),
  'visibility_follows_account' => strings.t('transactions.error.visibility'),
  'amount_out_of_range' => strings.t('amount.too_large'),
  'balance_out_of_range' => strings.t('transactions.error.balance'),
  'bulk_refused' => strings.t('transactions.error.many_refused'),
  'idempotency_in_progress' => strings.t('transactions.error.in_progress'),
  _ => null,
};

String transactionsFailureMessage(AppStrings strings, Object error, [Tried tried = Tried.change]) {
  final code = error is ApiFailure ? error.code : '';
  if (isLost(error) && tried != Tried.load) {
    return strings.t(switch (tried) {
      // The API keeps its answer to a request that failed there: sending it again brings the same one. 502 and 504 are of
      // a proxy that got no answer.
      Tried.record when error is ServerFailure && !const {502, 504}.contains(error.status) =>
        'transactions.error.maybe_added_new',
      Tried.record => 'transactions.error.maybe_added',
      Tried.addTemplate => 'templates.error.maybe_added',
      _ => 'transactions.error.maybe_done',
    });
  }
  if (code == 'idempotency_key_reused') return strings.t('transactions.error.maybe_added_new');
  // A field no form shows by itself: its own message says more than "check what you entered".
  if (error is ValidationFailure && error.fields.isNotEmpty) return error.first(error.fields.keys.first)!;
  if (error is ApiFailure && code == 'exchange_rate_missing') {
    final day = error.details['on'];
    return strings.t('transactions.error.no_rate', {'date': day is String ? formatIsoDay(strings, day) : ''});
  }
  if (error is ApiFailure && code == 'transaction_in_use') {
    return error.message.isEmpty ? strings.t('transactions.error.in_use') : error.message;
  }
  return refusalMessage(strings, code) ?? failureMessage(strings, error);
}

/// Whether nobody knows if what ended with [failure] was recorded. While the first try is still running too.
bool mayBeRecorded(ApiFailure failure) => isLost(failure) || failure.code.startsWith('idempotency_');

/// What to say about something that failed after its form was left. The next form records anew, so it never promises
/// that a second try is safe.
String leftFormMessage(AppStrings strings, ApiFailure failure, Tried tried) {
  final unknown = mayBeRecorded(failure);
  if (unknown && tried == Tried.record) return strings.t('transactions.error.maybe_added_look');
  if (unknown) return transactionsFailureMessage(strings, failure, tried);
  return strings.t('leave.not_saved', {'reason': transactionsFailureMessage(strings, failure, tried)});
}

/// The sentence under a form for [error]. Shows nothing when one of the form's [fields] says it already.
class TransactionsError extends StatelessWidget {
  const TransactionsError(this.error, {super.key, this.fields = const [], this.tried = Tried.change});

  final Object? error;
  final List<String> fields;
  final Tried tried;

  @override
  Widget build(BuildContext context) {
    final error = this.error;
    if (error == null) return const SizedBox.shrink();
    final atField = error is ValidationFailure && error.fields.keys.any((key) => fields.contains(fieldOf(key)));
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
      child: Semantics(
        liveRegion: true,
        child: Text(
          // The field may be out of sight.
          atField ? context.t('error.validation') : transactionsFailureMessage(context.strings, error, tried),
          key: const Key('form-error'),
          style: AppText.body.copyWith(color: AppColors.danger),
        ),
      ),
    );
  }
}

/// Says that something may be recorded, after [failure], and how to find out. Sending the same again does no harm
/// (`OnceKey`). Only when it [isStuck] a new request is needed: that one can record it twice, so it is asked for on
/// purpose, with [onAgain]. A form that leads elsewhere than to the list of transactions brings its own words.
class UnsureNotice extends ConsumerWidget {
  const UnsureNotice(
    this.failure, {
    super.key,
    required this.isStuck,
    required this.onLook,
    required this.onAgain,
    this.message,
    this.lookLabel,
    this.againLabel,
    this.lookPermission = 'transactions.view',
  });

  final ApiFailure failure;
  final bool isStuck;

  /// Opens the list.
  final VoidCallback onLook;

  /// Null while it is on its way.
  final VoidCallback? onAgain;
  final String? message;
  final String? lookLabel;
  final String? againLabel;

  /// What [onLook] needs.
  final String lookPermission;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Semantics(
    liveRegion: true,
    child: Container(
      padding: const EdgeInsetsDirectional.all(AppSpacing.lg),
      decoration: BoxDecoration(color: AppColors.primarySoft, borderRadius: BorderRadius.circular(AppRadius.tile)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            message ??
                (isStuck
                    ? context.t('transactions.error.maybe_added_new')
                    : transactionsFailureMessage(context.strings, failure, Tried.record)),
            key: const Key('form-error'),
            style: AppText.body.copyWith(color: AppColors.primaryStrong),
          ),
          if (ref.watch(canProvider(lookPermission)))
            AppButton(
              key: const Key('unsure-look'),
              label: lookLabel ?? context.t('transactions.unsure.look'),
              kind: AppButtonKind.text,
              expand: false,
              onPressed: onLook,
            ),
          if (isStuck)
            AppButton(
              key: const Key('unsure-again'),
              label: againLabel ?? context.t('transactions.unsure.again'),
              kind: AppButtonKind.secondary,
              onPressed: onAgain,
            ),
        ],
      ),
    ),
  );
}

/// `lines` of `payload.lines.2.amount`.
String fieldOf(String key) => (key.startsWith('payload.') ? key.substring('payload.'.length) : key).split('.').first;

/// The message for [field], also when the API names a part of it (`amount.currency`) or means a template's.
String? partError(Object? error, String field) {
  if (error is! ValidationFailure) return null;
  final key = error.fields.keys.where((key) => fieldOf(key) == field).firstOrNull;
  return key == null ? null : error.first(key);
}

/// [AsyncBody]'s error, but without "Try again" where asking once more brings the same answer.
class LoadError extends StatelessWidget {
  const LoadError(this.error, {super.key, required this.onRetry});

  final Object error;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) =>
      ErrorState.of(context, error, onRetry: error is ForbiddenFailure || error is NotFoundFailure ? null : onRetry);
}

/// [value] with its loading and error states.
class Loading<T> extends StatelessWidget {
  const Loading({super.key, required this.value, required this.onRetry, required this.builder, this.rows = 4});

  final AsyncValue<T> value;
  final VoidCallback onRetry;
  final Widget Function(BuildContext context, T value) builder;
  final int rows;

  @override
  Widget build(BuildContext context) => switch (value) {
    AsyncValue(:final value?) => builder(context, value),
    AsyncValue(:final error?) => LoadError(error, onRetry: onRetry),
    _ => LoadingBlocks(rows: rows),
  };
}

/// Shown above something that is an earlier answer, because the API could not be reached.
class OfflineNotice extends StatelessWidget {
  const OfflineNotice({super.key, required this.onRetry});

  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
    child: NoticeCard(
      message: context.t('home.offline'),
      actionLabel: context.t('common.try_again'),
      onAction: onRetry,
    ),
  );
}

/// The eye that hides amounts, for the title bar of a page.
class EyeAction extends StatelessWidget {
  const EyeAction({super.key});

  @override
  Widget build(BuildContext context) => const Padding(
    padding: EdgeInsetsDirectional.only(end: AppSpacing.md),
    child: BalanceToggleButton(),
  );
}

/// "Only you see it", with a lock: what is recorded in a private account.
class PrivateNote extends StatelessWidget {
  const PrivateNote({super.key});

  @override
  Widget build(BuildContext context) => Row(
    mainAxisSize: MainAxisSize.min,
    children: [
      const Icon(LucideIcons.lock, size: 14, color: AppColors.primaryStrong),
      const SizedBox(width: AppSpacing.xs),
      Flexible(child: StatusText(context.t('accounts.private'), color: AppColors.primaryStrong)),
    ],
  );
}

// ---------------------------------------------------------------------------------------------------------------
// Choices and fields

/// A choice of a few side by side, each with its [key] in the tree. Enlarged text shrinks to fit its part rather than
/// breaking a word in two.
class Segments<T> extends StatelessWidget {
  const Segments({super.key, required this.choices, required this.selected, required this.onChanged});

  /// The words for each, with a key for the tree.
  final Map<T, ({String key, String label})> choices;
  final T selected;
  final ValueChanged<T> onChanged;

  @override
  Widget build(BuildContext context) => Material(
    color: AppColors.surface,
    borderRadius: BorderRadius.circular(AppRadius.field),
    child: Padding(
      padding: const EdgeInsetsDirectional.all(AppSpacing.xs),
      child: Row(
        children: [
          for (final MapEntry(key: value, value: (:key, :label)) in choices.entries)
            Expanded(
              child: Semantics(
                button: true,
                selected: value == selected,
                inMutuallyExclusiveGroup: true,
                child: Material(
                  color: value == selected ? AppColors.primarySoft : AppColors.surface,
                  borderRadius: BorderRadius.circular(AppRadius.nav),
                  clipBehavior: Clip.antiAlias,
                  child: InkWell(
                    key: ValueKey(key),
                    onTap: () => onChanged(value),
                    child: Container(
                      constraints: const BoxConstraints(minHeight: AppSpacing.touch),
                      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.sm),
                      alignment: Alignment.center,
                      child: FittedBox(
                        fit: BoxFit.scaleDown,
                        child: Text(
                          label,
                          maxLines: 1,
                          style: AppText.button.copyWith(
                            color: value == selected ? AppColors.primaryStrong : AppColors.muted,
                          ),
                        ),
                      ),
                    ),
                  ),
                ),
              ),
            ),
        ],
      ),
    ),
  );
}

/// The filters of a list, one word each. [label] names the group for a screen reader.
class FilterChips extends StatelessWidget {
  const FilterChips({super.key, required this.label, required this.children});

  final String label;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => Semantics(
    container: true,
    explicitChildNodes: true,
    label: label,
    child: Wrap(spacing: AppSpacing.sm, children: children),
  );
}

class FilterChoice extends StatelessWidget {
  const FilterChoice({super.key, required this.label, required this.selected, required this.onTap, this.icon});

  final String label;
  final bool selected;
  final VoidCallback onTap;

  /// For one that opens more choices.
  final IconData? icon;

  @override
  Widget build(BuildContext context) {
    final color = selected ? AppColors.primaryStrong : AppColors.ink;
    return Semantics(
      button: true,
      selected: selected,
      child: TouchArea(
        onTap: onTap,
        child: Material(
          color: selected ? AppColors.primarySoft : AppColors.surface,
          borderRadius: BorderRadius.circular(AppRadius.pill),
          clipBehavior: Clip.antiAlias,
          child: InkWell(
            onTap: onTap,
            child: ConstrainedBox(
              constraints: const BoxConstraints(minWidth: AppSpacing.touch, minHeight: AppSpacing.chip),
              child: Padding(
                padding: const EdgeInsetsDirectional.symmetric(horizontal: 14, vertical: 4),
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    if (icon != null)
                      Padding(
                        padding: const EdgeInsetsDirectional.only(end: AppSpacing.sm),
                        child: Icon(icon, size: 18, color: color),
                      ),
                    Flexible(
                      child: Text(label, style: AppText.status.copyWith(color: color)),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// The API's or the form's message under a part of a form that has none of its own.
class FieldProblem extends StatelessWidget {
  const FieldProblem(this.message, {super.key});

  final String? message;

  @override
  Widget build(BuildContext context) => message == null
      ? const SizedBox.shrink()
      : Padding(
          padding: const EdgeInsetsDirectional.only(top: 6, start: AppSpacing.xs),
          child: Text(message!, style: AppText.caption.copyWith(color: AppColors.danger)),
        );
}

/// A row that shows what was picked and opens the choice. With [onClear] it can be taken off again.
class PickRow extends StatelessWidget {
  const PickRow({
    super.key,
    required this.title,
    required this.value,
    required this.onPick,
    this.none,
    this.onClear,
    this.clearLabel,
    this.error,
    this.leading,
    this.isPrivate = false,
    this.note,
  });

  final String title;

  /// Null when nothing is picked.
  final String? value;

  /// Shown in its place.
  final String? none;

  /// Null when it cannot be changed.
  final VoidCallback? onPick;
  final VoidCallback? onClear;
  final String? clearLabel;
  final String? error;
  final Widget? leading;

  /// Says that only the user sees what is recorded there.
  final bool isPrivate;

  /// A line under it.
  final String? note;

  @override
  Widget build(BuildContext context) {
    final clears = value != null && onClear != null;
    // A button of its own for a screen reader, also where it is the only one of its card.
    return Semantics(
      container: true,
      button: onPick != null,
      child: InkWell(
        onTap: onPick,
        child: ConstrainedBox(
          constraints: const BoxConstraints(minHeight: AppSpacing.rowMinHeight),
          child: Padding(
            padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
            child: Row(
              children: [
                if (leading != null)
                  Padding(
                    padding: const EdgeInsetsDirectional.only(end: AppSpacing.md),
                    child: leading,
                  ),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(title, style: AppText.caption),
                      Text(
                        value ?? none ?? '',
                        style: value == null ? AppText.body.copyWith(color: AppColors.muted) : AppText.rowTitle,
                      ),
                      if (isPrivate) const PrivateNote(),
                      if (note != null) Text(note!, style: AppText.caption),
                      if (error != null) Text(error!, style: AppText.status.copyWith(color: AppColors.danger)),
                    ],
                  ),
                ),
                if (clears)
                  IconButton(
                    tooltip: clearLabel,
                    constraints: const BoxConstraints.tightFor(
                      width: AppSpacing.iconButton,
                      height: AppSpacing.iconButton,
                    ),
                    icon: const Icon(LucideIcons.x, size: 20, color: AppColors.muted),
                    onPressed: onClear,
                  )
                else if (onPick != null)
                  const Icon(LucideIcons.chevronRightDir, size: 20, color: AppColors.muted),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

// ---------------------------------------------------------------------------------------------------------------
// Rows

/// A row of a list with an amount. The amount stands at the end where there is room, and under the words on a small
/// phone or with large text. A long one becomes smaller; it is never cut.
class RecordRow extends StatelessWidget {
  const RecordRow({
    super.key,
    required this.title,
    this.onTap,
    this.onLongPress,
    this.leading,
    this.lines = const [],
    this.amount,
    this.faded = false,
    this.trailing,
  });

  final String title;
  final Widget? leading;

  /// Captions and statuses under the title.
  final List<Widget> lines;
  final Widget? amount;
  final bool faded;
  final Widget? trailing;
  final VoidCallback? onTap;
  final VoidCallback? onLongPress;

  @override
  Widget build(BuildContext context) {
    final scale = MediaQuery.textScalerOf(context).scale(1);
    final row = LayoutBuilder(
      builder: (context, constraints) {
        final beside = constraints.maxWidth / scale >= 300;
        return ConstrainedBox(
          constraints: const BoxConstraints(minHeight: AppSpacing.rowMinHeight),
          child: Padding(
            padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
            child: Row(
              children: [
                if (leading != null)
                  Padding(
                    padding: const EdgeInsetsDirectional.only(end: AppSpacing.md),
                    child: leading,
                  ),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(
                        title,
                        maxLines: 3,
                        overflow: TextOverflow.ellipsis,
                        style: faded ? AppText.rowTitle.copyWith(color: AppColors.muted) : AppText.rowTitle,
                      ),
                      ...lines,
                      if (!beside) ?amount,
                    ],
                  ),
                ),
                if (beside && amount != null)
                  ConstrainedBox(
                    constraints: BoxConstraints(maxWidth: constraints.maxWidth * 0.42),
                    child: Padding(
                      padding: const EdgeInsetsDirectional.only(start: AppSpacing.md),
                      child: amount,
                    ),
                  ),
                if (trailing != null)
                  Padding(
                    padding: const EdgeInsetsDirectional.only(start: AppSpacing.md),
                    child: trailing,
                  ),
              ],
            ),
          ),
        );
      },
    );
    // Read as one thing: the name, the words and the amount.
    return MergeSemantics(
      child: onTap == null && onLongPress == null ? row : InkWell(onTap: onTap, onLongPress: onLongPress, child: row),
    );
  }
}

/// "Spent", "Received", "Moved".
String typeName(AppStrings strings, TransactionType type) => strings.t('transactions.type.${type.name}');

/// Null for what is recorded: that is the normal case, and says nothing.
String? statusName(AppStrings strings, TransactionStatus status) =>
    status == TransactionStatus.recorded ? null : strings.t('transactions.status.${status.name}');

/// "Moved to Bank account", or that the other account is private to somebody else. Null when it is no transfer.
String? movedWords(AppStrings strings, Transaction entry) {
  final other = entry.otherSide;
  if (other == null) return null;
  final way = entry.isIncoming ? 'from' : 'to';
  return other.isHidden
      ? strings.t('transactions.moved_${way}_hidden')
      : strings.t('transactions.moved_$way', {'account': other.account!.name});
}

String _categoryNames(AppStrings strings, Transaction entry) => entry.categories.isEmpty
    ? strings.t('categories.pick_none')
    : entry.categories.map((category) => category.name).join(strings.t('common.list_separator'));

/// What a transaction is called: what it was for, or the best there is instead of it.
String entryTitle(AppStrings strings, Transaction entry) {
  final description = entry.description?.trim() ?? '';
  if (description.isNotEmpty) return description;
  if (entry.contact case final contact?) return contact.name;
  if (movedWords(strings, entry) case final moved?) return moved;
  return entry.categories.isEmpty ? typeName(strings, entry.type) : _categoryNames(strings, entry);
}

/// The icon of a transaction: its category, the way it went, or that it waits.
class EntryIcon extends StatelessWidget {
  const EntryIcon(this.entry, {super.key});

  final Transaction entry;

  @override
  Widget build(BuildContext context) {
    final icon = switch (entry) {
      Transaction(status: TransactionStatus.waiting) => LucideIcons.clock,
      Transaction(status: TransactionStatus.draft) => LucideIcons.pencil,
      Transaction(status: TransactionStatus.cancelled) => LucideIcons.ban,
      Transaction(isTransfer: true) => LucideIcons.arrowLeftRight,
      Transaction(isSplit: true) => LucideIcons.split,
      _ => null,
    };
    if (icon != null) {
      return RoundIcon(icon, color: entry.isCancelled ? AppColors.muted : AppColors.primaryStrong);
    }
    final category = entry.categories.firstOrNull;
    return category == null
        ? RoundIcon(entry.isIncoming ? LucideIcons.arrowDownLeft : LucideIcons.arrowUpRight)
        : CategoryIcon(icon: category.icon, color: category.color);
  }
}

/// An icon on the same round ground as `CategoryIcon`.
class RoundIcon extends StatelessWidget {
  const RoundIcon(this.icon, {super.key, this.color = AppColors.primaryStrong});

  final IconData icon;
  final Color color;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
    child: Container(
      width: 40,
      height: 40,
      alignment: Alignment.center,
      decoration: const BoxDecoration(color: AppColors.ground, shape: BoxShape.circle),
      child: Icon(icon, size: 20, color: color),
    ),
  );
}

/// The amount of a transaction: what comes in has its `+`. A cancelled one counts for nothing.
class EntryFigure extends StatelessWidget {
  const EntryFigure(this.entry, {super.key, this.style = AppText.rowAmount});

  final Transaction entry;
  final TextStyle style;

  @override
  Widget build(BuildContext context) => MoneyText(
    entry.amount,
    style: entry.isCancelled ? style.copyWith(color: AppColors.muted) : style,
    sign: entry.isIncoming && !entry.isCancelled ? MoneySign.incoming : MoneySign.none,
  );
}

/// A transaction in a list: what it was for, its category and account, and what became of it in words.
class EntryRow extends ConsumerWidget {
  const EntryRow({
    super.key,
    required this.entry,
    this.onTap,
    this.onLongPress,
    this.chosen,
    this.problem,
    this.withDay = false,
  });

  final Transaction entry;
  final VoidCallback? onTap;
  final VoidCallback? onLongPress;

  /// Whether it is ticked, while rows are being chosen.
  final bool? chosen;

  /// Why it was refused, when many were changed at once.
  final String? problem;

  /// Where no heading says the day.
  final bool withDay;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final title = entryTitle(strings, entry);
    final under = [
      if (entry.isTransfer) movedWords(strings, entry)! else _categoryNames(strings, entry),
      entry.account.name,
      if (entry.contact case final contact?) contact.name,
    ].where((words) => words != title).join(' · ');
    final status = statusName(strings, entry.status);
    return RecordRow(
      leading: chosen == null
          ? EntryIcon(entry)
          : SizedBox(
              width: 40,
              child: Checkbox(value: chosen, onChanged: onTap == null ? null : (_) => onTap!()),
            ),
      title: title,
      faded: entry.isCancelled,
      onTap: onTap,
      onLongPress: onLongPress,
      amount: EntryFigure(entry),
      lines: [
        if (withDay) Text(dayName(context, entry.day, todayOnPhone(ref)), style: AppText.caption),
        Text(under, style: AppText.caption, maxLines: 3, overflow: TextOverflow.ellipsis),
        if (status != null) StatusText(status, color: entry.isCancelled ? AppColors.muted : AppColors.attention),
        if (problem != null) Semantics(liveRegion: true, child: StatusText(problem!, color: AppColors.danger)),
      ],
    );
  }
}

/// "Today", "Yesterday", "Tomorrow", or the date.
String dayName(BuildContext context, String day, String today) {
  String away(int days) {
    final now = DateTime.parse(today);
    return isoDay(DateTime(now.year, now.month, now.day + days));
  }

  if (day == today) return context.t('transactions.today');
  if (day == away(-1)) return context.t('transactions.yesterday');
  if (day == away(1)) return context.t('transactions.tomorrow');
  return formatIsoDay(context.strings, day);
}

/// The icon of a part of the amount.
class EntryLineIcon extends StatelessWidget {
  const EntryLineIcon(this.line, {super.key});

  final EntryLine line;

  @override
  Widget build(BuildContext context) => CategoryIcon(icon: line.category?.icon, color: line.category?.color);
}
