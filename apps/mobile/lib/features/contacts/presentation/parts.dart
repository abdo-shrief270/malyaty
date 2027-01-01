import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/contact.dart';
import '../domain/due.dart';
import 'contacts_providers.dart';

/// How long the typing pauses before the API is asked.
const searchPause = Duration(milliseconds: 300);

/// [text] left to right, as a phone number and an email address are written also inside Arabic text.
String leftToRight(String text) => '\u2066$text\u2069';

// ---------------------------------------------------------------------------------------------------------------
// Whose screen it is

/// Around a screen or a sheet about one workspace: it closes when the user or the workspace changes, so that nothing of
/// one is shown or sent in the next.
class OwnerGuard extends ConsumerStatefulWidget {
  const OwnerGuard({super.key, required this.child, this.isSheet = false});

  final Widget child;

  /// A sheet closes alone, without an answer: what is under it is not this feature's. A screen closes with everything
  /// that was opened on the way to it.
  final bool isSheet;

  @override
  ConsumerState<OwnerGuard> createState() => _OwnerGuardState();
}

class _OwnerGuardState extends ConsumerState<OwnerGuard> {
  late final String _owner = ref.read(contactsOwnerProvider);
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
    if (ref.watch(contactsOwnerProvider) != _owner) _leave();
    return _left ? const Scaffold(body: SizedBox.shrink()) : widget.child;
  }
}

// ---------------------------------------------------------------------------------------------------------------
// Failures

/// What was tried when something failed: a lost answer means something else for each.
enum Tried { load, addContact, addDue, pay, change }

/// Whether nobody knows what became of the write that ended with [error].
bool _isLost(Object error) => error is NetworkFailure || (error is ServerFailure && error.status != 503);

String contactsFailureMessage(AppStrings strings, Object error, [Tried tried = Tried.change]) {
  if (_isLost(error) && tried != Tried.load) {
    return strings.t(switch (tried) {
      Tried.addContact => 'contacts.error.maybe_added',
      // The API keeps its answer to a request that failed there: sending it again brings the same one.
      Tried.addDue when error is ServerFailure => 'dues.error.maybe_added_look',
      Tried.addDue => 'dues.error.maybe_added',
      Tried.pay => 'dues.error.maybe_paid',
      _ => 'contacts.error.maybe_done',
    });
  }
  // A field no form shows by itself: its own message says more than "check what you entered".
  if (error is ValidationFailure && error.fields.isNotEmpty) return error.first(error.fields.keys.first)!;
  return switch (error is ApiFailure ? error.code : '') {
    'contact_in_use' => strings.t('contacts.error.in_use'),
    'due_has_payments' => strings.t('dues.error.has_payments'),
    'due_has_origin' => strings.t('dues.error.has_origin'),
    'loan_is_recorded' => strings.t('dues.error.loan_is_recorded'),
    'loan_is_taken_back' => strings.t('dues.error.loan_is_taken_back'),
    'due_in_use' => strings.t('dues.error.held'),
    'due_busy' => strings.t('dues.error.busy'),
    'due_cancelled' => strings.t('dues.error.cancelled'),
    'due_changed' => strings.t('dues.error.changed'),
    'due_over_settled' => strings.t('dues.error.over_settled'),
    'due_currency_mismatch' => strings.t('dues.error.currency'),
    'contact_is_archived' => strings.t('dues.error.contact_archived'),
    'transaction_over_used' => strings.t('dues.error.over_used'),
    'transaction_in_use' => strings.t('dues.error.in_use'),
    'transaction_already_linked' => strings.t('dues.error.already_linked'),
    'exchange_rate_missing' => strings.t('transactions.rate_needed'),
    'amount_out_of_range' => strings.t('amount.too_large'),
    'balance_out_of_range' => strings.t('transactions.error.balance'),
    'idempotency_in_progress' => strings.t('dues.error.in_progress'),
    'idempotency_key_reused' => strings.t('dues.error.maybe_added_look'),
    _ => failureMessage(strings, error),
  };
}

/// What to say about a save that failed after its form was left. The next form records a due anew, so it never promises
/// that a second try is safe.
String leftFormMessage(AppStrings strings, ApiFailure failure, Tried tried) {
  final unknown = _isLost(failure) || failure.code.startsWith('idempotency_');
  if (unknown && tried == Tried.addDue) return strings.t('dues.error.maybe_added_look');
  if (unknown && tried == Tried.pay) return strings.t('dues.error.maybe_paid');
  if (unknown) return contactsFailureMessage(strings, failure, tried);
  return strings.t('leave.not_saved', {'reason': contactsFailureMessage(strings, failure, tried)});
}

/// The sentence under a form for [error]. Shows nothing when one of the form's [fields] says it already.
class ContactsError extends StatelessWidget {
  const ContactsError(this.error, {super.key, this.fields = const [], this.tried = Tried.change});

  final Object? error;
  final List<String> fields;
  final Tried tried;

  @override
  Widget build(BuildContext context) {
    final error = this.error;
    if (error == null) return const SizedBox.shrink();
    if (error is ValidationFailure && error.fields.keys.any((key) => fields.contains(key.split('.').first))) {
      return const SizedBox.shrink();
    }
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
      child: Semantics(
        liveRegion: true,
        child: Text(
          contactsFailureMessage(context.strings, error, tried),
          key: const Key('form-error'),
          style: AppText.body.copyWith(color: AppColors.danger),
        ),
      ),
    );
  }
}

/// The message for [field], also when the API names a part of it (`amount.currency`).
String? partError(Object? error, String field) {
  if (error is! ValidationFailure) return null;
  final key = error.fields.keys.where((key) => key == field || key.startsWith('$field.')).firstOrNull;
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

/// The button that brings the next page of [feed], and why the last try failed.
class MoreButton extends StatelessWidget {
  const MoreButton({super.key, required this.feed, required this.onMore});

  final Feed<Object?> feed;
  final VoidCallback onMore;

  @override
  Widget build(BuildContext context) {
    if (feed.nextCursor == null) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.lg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (feed.moreError != null) ContactsError(feed.moreError, tried: Tried.load),
          AppButton(
            key: const Key('feed-more'),
            label: context.t(feed.moreError == null ? 'common.show_more' : 'common.try_again'),
            kind: AppButtonKind.secondary,
            loading: feed.loadingMore,
            onPressed: onMore,
          ),
        ],
      ),
    );
  }
}

// ---------------------------------------------------------------------------------------------------------------
// Choices and fields

/// A choice of two side by side. Enlarged text shrinks to fit its part rather than breaking a word in two.
class DirectionChoice extends StatelessWidget {
  const DirectionChoice({super.key, required this.selected, required this.onChanged});

  final DueDirection selected;
  final ValueChanged<DueDirection> onChanged;

  @override
  Widget build(BuildContext context) => Material(
    color: AppColors.surface,
    borderRadius: BorderRadius.circular(AppRadius.field),
    child: Padding(
      padding: const EdgeInsetsDirectional.all(AppSpacing.xs),
      child: Row(
        children: [
          for (final direction in DueDirection.values)
            Expanded(
              child: Semantics(
                button: true,
                selected: direction == selected,
                inMutuallyExclusiveGroup: true,
                child: Material(
                  color: direction == selected ? AppColors.primarySoft : AppColors.surface,
                  borderRadius: BorderRadius.circular(AppRadius.nav),
                  clipBehavior: Clip.antiAlias,
                  child: InkWell(
                    key: ValueKey('direction-${direction.name}'),
                    onTap: () => onChanged(direction),
                    child: Container(
                      constraints: const BoxConstraints(minHeight: AppSpacing.touch),
                      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.sm),
                      alignment: Alignment.center,
                      child: FittedBox(
                        fit: BoxFit.scaleDown,
                        child: Text(
                          context.t('dues.${direction.name}'),
                          maxLines: 1,
                          style: AppText.button.copyWith(
                            color: direction == selected ? AppColors.primaryStrong : AppColors.muted,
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

/// The mark at the end of the row that is chosen now.
class ChosenMark extends StatelessWidget {
  const ChosenMark({super.key});

  @override
  Widget build(BuildContext context) => Semantics(
    label: context.t('common.selected'),
    child: const Icon(LucideIcons.check, color: AppColors.primary),
  );
}

/// The words above a part of a form.
class FieldLabel extends StatelessWidget {
  const FieldLabel(this.text, {super.key});

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(start: AppSpacing.xs, bottom: 6),
    child: Text(
      text,
      style: AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w600),
    ),
  );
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

/// Notes: like `AppTextField`, over several lines.
class NotesField extends StatelessWidget {
  const NotesField({super.key, required this.label, required this.controller, this.error, this.onChanged});

  /// The longest text the API takes.
  static const maxLength = 2000;

  final String label;
  final TextEditingController controller;
  final String? error;
  final ValueChanged<String>? onChanged;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    mainAxisSize: MainAxisSize.min,
    children: [
      FieldLabel(label),
      TextField(
        controller: controller,
        minLines: 2,
        maxLines: 6,
        keyboardType: TextInputType.multiline,
        inputFormatters: [LengthLimitingTextInputFormatter(maxLength)],
        onChanged: onChanged,
        style: AppText.body,
        decoration: InputDecoration(errorText: error),
      ),
    ],
  );
}

/// A row that shows a day, opens the calendar and can be cleared.
class DayRow extends StatelessWidget {
  const DayRow({
    super.key,
    required this.title,
    required this.day,
    required this.none,
    required this.clearLabel,
    required this.onPick,
    required this.onClear,
    this.error,
  });

  final String title;

  /// `YYYY-MM-DD`, or null.
  final String? day;

  /// Shown when there is no day.
  final String none;
  final String clearLabel;
  final VoidCallback onPick;
  final VoidCallback onClear;
  final String? error;

  @override
  Widget build(BuildContext context) => AppListRow(
    title: title,
    caption: day == null ? none : formatIsoDay(context.strings, day!),
    status: error,
    statusColor: AppColors.danger,
    chevron: day == null,
    onTap: onPick,
    trailing: day == null
        ? null
        : IconButton(
            tooltip: clearLabel,
            constraints: const BoxConstraints.tightFor(width: AppSpacing.iconButton, height: AppSpacing.iconButton),
            icon: const Icon(LucideIcons.x, size: 20, color: AppColors.muted),
            onPressed: onClear,
          ),
  );
}

// ---------------------------------------------------------------------------------------------------------------
// Rows

/// A row of a list with an amount. The amount stands at the end where there is room, and under the words on a small
/// phone or with large text. A long one becomes smaller; it is never cut.
class RecordRow extends StatelessWidget {
  const RecordRow({
    super.key,
    required this.title,
    required this.onTap,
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
                      Text(title, style: faded ? AppText.rowTitle.copyWith(color: AppColors.muted) : AppText.rowTitle),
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
    return onTap == null
        ? MergeSemantics(child: row)
        : MergeSemantics(
            child: InkWell(onTap: onTap, child: row),
          );
  }
}

/// "Client, vendor".
String roleNames(AppStrings strings, Set<ContactRole> roles) => ContactRole.values
    .where(roles.contains)
    .map((role) => strings.t('contacts.role.${role.name}'))
    .join(strings.t('common.list_separator'));

/// A contact in a list: who it is, and what is open in words, one amount for each currency.
class ContactRow extends StatelessWidget {
  const ContactRow({super.key, required this.contact, required this.onTap, this.trailing});

  final Contact contact;
  final VoidCallback onTap;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) => RecordRow(
    leading: InitialsAvatar(name: contact.name),
    title: contact.name,
    faded: contact.isArchived,
    trailing: trailing,
    onTap: onTap,
    lines: [
      if (contact.roles.isNotEmpty) Text(roleNames(context.strings, contact.roles), style: AppText.caption),
      if (contact.balance case final balance?) ...[
        if (balance.receivable.isNotEmpty) OpenLine(balance.receivable, direction: DueDirection.receivable),
        if (balance.payable.isNotEmpty) OpenLine(balance.payable, direction: DueDirection.payable),
      ],
    ],
  );
}

/// "Owes you EGP 500, USD 20".
class OpenLine extends ConsumerWidget {
  const OpenLine(this.amounts, {super.key, required this.direction});

  final List<Money> amounts;
  final DueDirection direction;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final format = ref.watch(moneyFormatterProvider).format;
    final incoming = direction == DueDirection.receivable;
    final key = incoming ? 'balance.owes_you' : 'balance.you_owe';
    final written = amounts.map(format).join(context.t('common.list_separator'));
    return Text(
      context.t(key, {'amounts': written}),
      semanticsLabel: ref.watch(balanceHiddenProvider)
          ? context.t(key, {'amounts': context.t('privacy.amount_hidden')})
          : null,
      style: AppText.status.copyWith(color: incoming ? AppColors.positive : AppColors.ink),
    );
  }
}

/// What became of a due, in words: late, when it is due, paid, cancelled.
List<Widget> dueStatus(BuildContext context, Due due) {
  String on(String key) => context.t(key, {'date': formatIsoDay(context.strings, due.dueOn!)});
  return [
    if (due.status == DueStatus.cancelled)
      StatusText(context.t('dues.cancelled'), color: AppColors.muted)
    else if (due.status == DueStatus.settled)
      StatusText(context.t('dues.settled'), color: AppColors.positive)
    else if (due.isOverdue && due.dueOn != null)
      StatusText(on('dues.late'))
    else
      Text(due.dueOn == null ? context.t('dues.no_day') : on('dues.on_day'), style: AppText.caption),
    if (due.status == DueStatus.partial) Text(context.t('dues.partly'), style: AppText.caption),
    if (due.isOwed && (due.waiting?.amount ?? 0) != 0)
      StatusText(context.t('dues.payment_waiting'), color: AppColors.attention),
  ];
}

/// Who owes whom, in words, or who did once it is paid or cancelled.
String dueSentence(AppStrings strings, Due due) => strings.t(
  switch ((due.direction, due.isOwed)) {
    (DueDirection.receivable, true) => 'dues.you_get',
    (DueDirection.receivable, false) => 'dues.you_got',
    (DueDirection.payable, true) => 'dues.you_give',
    (DueDirection.payable, false) => 'dues.you_gave',
  },
  {'name': due.contact.name},
);

/// What stays owed of [due], in words, with what of it waits to be counted. With [adding] it is said before that is saved:
/// [waits] when it will not count at once. The one sentence for every place that tells it.
String staysOwedSentence(AppStrings strings, MoneyFormatter formatter, Due due, {Money? adding, bool waits = false}) {
  final (:owed, :waiting) = staysOwed(due, adding: adding, waits: waits);
  if (owed.amount <= 0) return strings.t(adding == null ? 'dues.stays_none.now' : 'dues.stays_none.after');
  return [
    strings.t(adding == null ? 'dues.stays.now' : 'dues.stays.after', {'amount': formatter.format(owed)}),
    if (waiting.amount >= owed.amount)
      strings.t('dues.stays.all_waiting')
    else if (waiting.amount > 0)
      strings.t('dues.stays.waiting', {'amount': formatter.format(waiting)}),
  ].join(' ');
}

/// A due in a list. On the screen of its contact it is named by what it is for. With [onSettle] a payment can be recorded
/// from here.
class DueRow extends StatelessWidget {
  const DueRow({super.key, required this.due, required this.onTap, this.onSettle, this.withContact = true});

  final Due due;
  final bool withContact;
  final VoidCallback onTap;
  final VoidCallback? onSettle;

  @override
  Widget build(BuildContext context) {
    final row = RecordRow(
      title: withContact ? due.contact.name : due.title,
      faded: due.isCancelled,
      onTap: onTap,
      amount: DueFigure(due),
      lines: [
        Text(
          withContact ? due.title : context.t('dues.${due.direction.name}${due.isOwed ? '' : '_past'}'),
          style: AppText.caption,
        ),
        ...dueStatus(context, due),
      ],
    );
    if (onSettle == null) return row;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        row,
        Padding(
          padding: const EdgeInsetsDirectional.only(start: AppSpacing.sm, bottom: AppSpacing.xs),
          child: AppButton(
            key: ValueKey('settle-${due.id}'),
            label: context.t('dues.pay.${due.direction.name}'),
            kind: AppButtonKind.text,
            expand: false,
            onPressed: onSettle,
          ),
        ),
      ],
    );
  }
}

/// What is still owed of a due, or the whole amount once it is paid or cancelled. What comes in has its `+`.
class DueFigure extends StatelessWidget {
  const DueFigure(this.due, {super.key, this.style = AppText.rowAmount});

  final Due due;
  final TextStyle style;

  @override
  Widget build(BuildContext context) => MoneyText(
    due.isOwed ? due.remaining : due.amount,
    style: due.isCancelled ? style.copyWith(color: AppColors.muted) : style,
    sign: due.direction == DueDirection.receivable && !due.isCancelled ? MoneySign.incoming : MoneySign.none,
  );
}

/// A total from the API in the base currency: marked as approximate when currencies were converted for it, with the ones
/// that are missing from it named.
class TotalFigure extends ConsumerWidget {
  const TotalFigure(this.money, {super.key, required this.isConverted, required this.unconverted});

  final Money money;
  final bool isConverted;
  final List<String> unconverted;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final formatter = ref.watch(moneyFormatterProvider);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        Row(
          children: [
            if (isConverted)
              const ExcludeSemantics(
                child: Padding(
                  padding: EdgeInsetsDirectional.only(end: 6),
                  child: Text('≈', style: AppText.statFigure),
                ),
              ),
            Flexible(child: MoneyText(money, style: AppText.pageTitle)),
          ],
        ),
        if (isConverted) Text(context.t('balance.converted'), style: AppText.caption),
        if (unconverted.isNotEmpty)
          Text(
            context.t('balance.unconverted', {
              'currencies': unconverted.map(formatter.currencyLabel).join(context.t('common.list_separator')),
            }),
            style: AppText.status.copyWith(color: AppColors.attention),
          ),
      ],
    );
  }
}
