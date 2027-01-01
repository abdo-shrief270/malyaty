import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show openContact;
import '../../transactions/transactions_feature.dart'
    show EyeAction, Feed, LoadError, Loading, OfflineNotice, OwnerGuard, PrivateNote, isLost;
import '../data/scheduled_api.dart';
import '../domain/scheduled_item.dart';
import 'answers.dart';
import 'parts.dart';
import 'scheduled_form_screen.dart';
import 'scheduled_providers.dart';

/// Opens what repeats by its [id]. It needs `scheduled.view`.
Future<void> openScheduledItem(BuildContext context, String id) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: ScheduledItemScreen(id: id)),
  ),
);

/// One thing that repeats: what it is, the days that come, and what was recorded of it. What can be done comes from
/// `can`.
class ScheduledItemScreen extends ConsumerStatefulWidget {
  const ScheduledItemScreen({super.key, required this.id});

  final String id;

  @override
  ConsumerState<ScheduledItemScreen> createState() => _ScheduledItemScreenState();
}

class _ScheduledItemScreenState extends ConsumerState<ScheduledItemScreen> {
  /// Which change is on its way.
  String? _busy;
  Object? _error;

  late final OccurrenceQuery _coming = (part: OccurrencePart.coming, itemId: widget.id);
  late final OccurrenceQuery _past = (part: OccurrencePart.past, itemId: widget.id);

  Future<void> _refresh() => Future.wait([
    ref.read(scheduledItemLoaderProvider(widget.id).notifier).refresh(),
    ref.read(occurrencesLoaderProvider(_coming).notifier).refresh(),
    ref.read(occurrencesLoaderProvider(_past).notifier).refresh(),
  ]);

  /// Sends a change. [isDone] tells after a refusal or a lost answer whether it is as it was wanted all the same, by this
  /// or by somebody else.
  Future<bool> _run(
    String what,
    Future<void> Function(ScheduledChanges changes) write,
    Future<bool> Function(ApiFailure failure) isDone,
  ) async {
    // The answer may come after the user left the screen or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(scheduledOwnerProvider);
    bool isHere() => container.read(scheduledOwnerProvider) == owner;
    setState(() {
      _busy = what;
      _error = null;
    });
    try {
      try {
        await write(ref.read(scheduledChangesProvider.notifier));
      } on ApiFailure catch (failure) {
        if (!mounted || !(failure is ConflictFailure || isLost(failure)) || !await isDone(failure)) rethrow;
      }
      if (isHere()) messages.say(messages.strings.t('scheduled.$what.done'));
      if (mounted) setState(() => _busy = null);
      return true;
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() {
          _busy = null;
          _error = failure;
        });
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(scheduledFailureMessage(messages.strings, failure));
      }
      return false;
    }
  }

  Future<void> _setPaused(bool isPaused) => _run(
    isPaused ? 'pause' : 'resume',
    (changes) => isPaused ? changes.pause(widget.id) : changes.resume(widget.id),
    (_) async {
      final now = await itemNow(ref, widget.id);
      return now != null && (now.status == ScheduledStatus.paused) == isPaused;
    },
  );

  Future<void> _remove(ScheduledItem item) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('scheduled.remove.title', {'title': isolated(item.title)}),
      message: context.t('scheduled.remove.text'),
      confirmLabel: context.t('scheduled.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    final removed = await _run('remove', (changes) => changes.delete(item.id), (failure) async {
      await itemNow(ref, item.id);
      return mounted && isLost(failure) && ref.read(scheduledItemProvider(item.id)).error is NotFoundFailure;
    });
    if (removed && mounted) closePage<void>(context);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(scheduledItemProvider(widget.id), (before, now) {
      // Deleted by somebody else: the lists behind this screen still name it.
      if (now.error is NotFoundFailure && before?.error is! NotFoundFailure) {
        // Not while the providers are at it: the days are asked for again too.
        scheduleMicrotask(() {
          if (mounted) ref.read(scheduledChangesProvider.notifier).gone(widget.id);
        });
      }
    });
    final loaded = ref.watch(scheduledItemProvider(widget.id));
    return AppPage(
      title: context.t('scheduled.title'),
      onRefresh: _refresh,
      actions: [if (loaded.hasValue) const EyeAction()],
      children: loaded.error is NotFoundFailure
          ? [EmptyState(message: context.t('scheduled.gone'))]
          : [
              Loading<Loaded<ScheduledItem>>(
                value: loaded,
                onRetry: () => unawaited(_refresh()),
                builder: (context, loaded) =>
                    Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context, loaded)),
              ),
            ],
    );
  }

  List<Widget> _content(BuildContext context, Loaded<ScheduledItem> loaded) {
    final (value: item, :stale) = loaded;
    final ends = item.status == ScheduledStatus.completed;
    return [
      if (stale) OfflineNotice(onRetry: () => unawaited(_refresh())),
      Text(context.t('scheduled.each_time.${item.direction.name}'), style: AppText.heroLabel),
      PlannedFigure(item.amount, direction: item.direction, isGuess: item.isEstimate, style: AppText.heroFigure),
      Text(item.title, style: AppText.rowTitle),
      Text(planWords(context.strings, item), key: const Key('item-plan'), style: AppText.caption),
      if (item.isPrivate) const PrivateNote(),
      if (!item.isActive) ...[
        const SizedBox(height: AppSpacing.md),
        NoticeCard(
          key: const Key('item-status'),
          icon: ends ? LucideIcons.check : LucideIcons.pause,
          message: context.t('scheduled.status_text.${item.status.name}'),
        ),
      ],
      const SectionGap(),
      if (!ends) ..._days(context, item, _coming, 'scheduled.coming'),
      _facts(context, item),
      const SectionGap(),
      ScheduledError(_error),
      ..._buttons(context, item),
      ..._days(context, item, _past, 'scheduled.past'),
    ];
  }

  /// The days that come, or the ones somebody decided about. The second part shows up only when there are any.
  List<Widget> _days(BuildContext context, ScheduledItem item, OccurrenceQuery query, String title) {
    final days = ref.watch(occurrencesProvider(query));
    final feed = days.value;
    final isComing = query.part == OccurrencePart.coming;
    if (!isComing && (feed == null ? !days.hasError : feed.items.isEmpty)) return const [];
    return [
      SectionTitle(title: context.t(title)),
      const SizedBox(height: AppSpacing.sm),
      if (feed != null && feed.items.isEmpty)
        EmptyState(message: context.t('scheduled.coming_empty'))
      else if (feed != null) ...[
        AppListCard(
          key: Key('days-${query.part.name}'),
          children: [
            for (final (index, day) in feed.items.indexed)
              OccurrenceRow(
                key: ValueKey('day-${day.id}'),
                occurrence: day,
                ofItem: true,
                answers: isComing ? _answersOf(item, feed, index) : RowAnswers.all,
              ),
          ],
        ),
        MoreButton(
          key: Key('more-${query.part.name}'),
          feed: feed,
          onMore: ref.read(occurrencesLoaderProvider(query).notifier).loadMore,
        ),
      ] else if (days.hasError)
        LoadError(days.error!, onRetry: () => ref.invalidate(occurrencesLoaderProvider(query)))
      else
        const LoadingBlocks(rows: 2),
      const SectionGap(),
    ];
  }

  /// Of the days to come only the first can be paid ahead. Any other can be left out.
  static RowAnswers _answersOf(ScheduledItem item, Feed<Occurrence> feed, int index) {
    final day = feed.items[index];
    if (item.status == ScheduledStatus.paused && day.entry == null) return RowAnswers.none;
    return day.isWaiting || index == 0 || feed.items[index - 1].isWaiting ? RowAnswers.all : RowAnswers.skip;
  }

  Widget _facts(BuildContext context, ScheduledItem item) {
    final contact = item.contact;
    final opensContact = contact != null && ref.watch(canProvider('contacts.view'));
    return AppListCard(
      key: const Key('item-facts'),
      children: [
        // Closer together than rows that open something.
        Padding(
          padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.sm),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              _Fact(
                context.t('scheduled.facts.mode'),
                context.t(item.isEstimate ? 'scheduled.modes.estimate' : 'scheduled.modes.${item.mode.api}.title'),
              ),
              _Fact(context.t('scheduled.facts.account_${item.direction.name}'), item.account.name),
              _Fact(context.t('scheduled.facts.kind'), context.t('scheduled.kinds.${item.kind.api}')),
              if (item.category case final category?) _Fact(context.t('scheduled.facts.category'), category.name),
              if (contact != null)
                _Fact(
                  context.t('scheduled.facts.contact'),
                  contact.name,
                  key: const Key('item-contact'),
                  onTap: opensContact ? () => openContact(context, contact.id) : null,
                ),
              if (item.schedule.lastOn case final last?)
                _Fact(context.t('scheduled.facts.last'), formatIsoDay(context.strings, last)),
            ],
          ),
        ),
      ],
    );
  }

  List<Widget> _buttons(BuildContext context, ScheduledItem item) {
    Widget button(
      String what,
      String label,
      IconData icon,
      VoidCallback onPressed, {
      AppButtonKind kind = AppButtonKind.secondary,
    }) => Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
      child: AppButton(
        key: Key('item-$what'),
        label: context.t(label),
        icon: icon,
        kind: kind,
        loading: _busy == what,
        onPressed: _busy == null ? onPressed : null,
      ),
    );
    final buttons = [
      if (item.canResume)
        button(
          'resume',
          'scheduled.resume.action',
          LucideIcons.play,
          () => _setPaused(false),
          kind: AppButtonKind.primary,
        ),
      if (item.canUpdate && !item.kind.isInParts)
        button('edit', 'scheduled.edit', LucideIcons.pencil, () => editScheduled(context, item)),
      if (item.canPause) button('pause', 'scheduled.pause.action', LucideIcons.pause, () => _setPaused(true)),
      if (item.canDelete)
        button('remove', 'scheduled.delete', LucideIcons.trash2, () => _remove(item), kind: AppButtonKind.danger),
    ];
    return buttons.isEmpty ? const [] : [...buttons, const SizedBox(height: AppSpacing.md)];
  }
}

/// What it is, in a line: the name of it at the start, and the answer at the end or under it.
class _Fact extends StatelessWidget {
  const _Fact(this.label, this.value, {super.key, this.onTap});

  final String label;
  final String value;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final row = ConstrainedBox(
      constraints: BoxConstraints(minHeight: onTap == null ? 0 : AppSpacing.touch),
      child: Padding(
        padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.sm),
        child: Row(
          children: [
            Expanded(
              child: Wrap(
                alignment: WrapAlignment.spaceBetween,
                spacing: AppSpacing.md,
                children: [
                  Text(label, style: AppText.body.copyWith(color: AppColors.muted)),
                  Text(value, style: AppText.body),
                ],
              ),
            ),
            if (onTap != null)
              const Padding(
                padding: EdgeInsetsDirectional.only(start: AppSpacing.sm),
                child: Icon(LucideIcons.chevronRightDir, size: 20, color: AppColors.muted),
              ),
          ],
        ),
      ),
    );
    return MergeSemantics(
      child: onTap == null ? row : InkWell(onTap: onTap, child: row),
    );
  }
}
