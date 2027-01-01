import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../holdings/holdings_feature.dart' show WritingState, openOwned;
import '../../people_ledger/people_ledger_feature.dart' show FactRow;
import '../../projects/projects_feature.dart' show isolate;
import '../../scheduled/scheduled_feature.dart' show openScheduledItem;
import '../../transactions/transactions_feature.dart' show LoadError, OfflineNotice;
import '../domain/cost_center.dart';
import 'asset_words.dart';
import 'cost_centers_providers.dart';
import 'parts.dart';
import 'reminder_act_screen.dart';
import 'reminder_form_screen.dart';

/// Opens the page of [reminder], of the car or the other thing [assetId].
Future<void> openReminder(BuildContext context, String assetId, AssetReminder reminder) =>
    openOwned<void>(context, _ReminderScreen(assetId, reminder));

/// One thing to remember, and what to do about it: it was done, it has to wait, change it, or take it away. What somebody may
/// do is in its `can`; anybody can look.
class _ReminderScreen extends ConsumerStatefulWidget {
  const _ReminderScreen(this.assetId, this.opened);

  final String assetId;

  /// As the page before this one showed it. The API says what it is now.
  final AssetReminder opened;

  @override
  ConsumerState<_ReminderScreen> createState() => _ReminderScreenState();
}

class _ReminderScreenState extends ConsumerState<_ReminderScreen> with WritingState {
  late AssetReminder _last = widget.opened;

  /// It is being deleted: it stays on the screen until the screen is closed.
  bool _isLeaving = false;

  @override
  Map<String, String> get codes => costCenterCodes;

  Future<void> _delete() async {
    final reminder = _last;
    final confirmed = await showAppConfirm(
      context,
      title: context.t('cost_centers.reminder.remove.title', {'title': isolate(reminder.title)}),
      message: context.t('cost_centers.reminder.remove.text'),
      confirmLabel: context.t('cost_centers.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    _isLeaving = true;
    await send(
      () => ref.read(costCenterChangesProvider.notifier).deleteReminder(reminder),
      at: 'delete',
      isForm: false,
      done: (strings, _) => strings.t('cost_centers.reminder.remove.done'),
      then: (_) => closePage<void>(context),
      refused: (_) => setState(() => _isLeaving = false),
    );
  }

  /// What is done leads back to what is left.
  Future<void> _act(Future<bool> Function() act) async {
    if (await act() && mounted) closePage<void>(context);
  }

  @override
  Widget build(BuildContext context) {
    final loader = assetRemindersLoaderProvider(widget.assetId);
    final feed = ref.watch(assetRemindersProvider(widget.assetId));
    final now = feed.value?.items.where((one) => one.id == _last.id).firstOrNull;
    final failure = feed.hasValue ? null : feed.error;
    final isGone = !_isLeaving && (failure is NotFoundFailure || (feed.hasValue && now == null));
    if (now != null) _last = now;
    final reminder = _last;
    final words = AssetWords.of(context, ref);
    final isStale = failure != null || (feed.value?.fromCache ?? false);
    final page = ref.watch(assetPageProvider(widget.assetId)).value?.value;
    final mayAct = !isGone && !isStale && reminder.canComplete && !reminder.isDone;
    final left = words.left(reminder);
    final repeats = words.repeats(reminder);
    void retry() => ref.invalidate(loader);
    return AppPage(
      title: reminder.title,
      onRefresh: () => ref.read(loader.notifier).refresh(),
      bottom: mayAct
          ? AppButton(
              key: const Key('reminder-done'),
              label: context.t('cost_centers.reminder.done.action'),
              icon: LucideIcons.check,
              onPressed: busy == null
                  ? () => _act(() => completeReminder(context, reminder, reading: page?.one.odometer?.value))
                  : null,
            )
          : null,
      children: [
        if (isGone)
          EmptyState(message: context.t('cost_centers.gone'))
        else if (failure is ForbiddenFailure)
          LoadError(failure, onRetry: retry)
        else ...[
          if (failure != null) ...[
            LoadError(failure, onRetry: retry),
            const SectionGap(),
          ] else if (isStale)
            OfflineNotice(onRetry: retry),
          Text(reminder.assetName, style: AppText.body.copyWith(color: AppColors.muted)),
          const SectionGap(factor: 0.5),
          AppListCard(
            key: const Key('reminder-facts'),
            children: [
              FactRow.words(label: context.t('cost_centers.reminder.facts.when'), text: words.due(reminder)),
              if (reminder.isDone)
                FactRow(
                  label: context.t('cost_centers.reminder.facts.left'),
                  value: StatusText(context.t('cost_centers.reminder.is_done'), color: AppColors.positive),
                )
              else if (left != null)
                FactRow(
                  label: context.t('cost_centers.reminder.facts.left'),
                  value: reminder.isMarked ? StatusText(left) : Text(left, style: AppText.body),
                ),
              if (repeats.isNotEmpty)
                FactRow.words(label: context.t('cost_centers.reminder.facts.repeats'), text: repeats),
              if (reminder.amount case final amount?)
                FactRow(label: context.t('cost_centers.reminder.facts.amount'), value: MoneyText(amount)),
              if (reminder.lastDoneOn case final day?)
                FactRow.words(
                  label: context.t('cost_centers.reminder.facts.last'),
                  text: [
                    words.day(day),
                    if (reminder.lastDoneOdometer case final reading?) words.km(reading),
                  ].join(' · '),
                ),
              if (reminder.paidBy case final item?)
                FactRow.words(
                  key: const Key('reminder-paid-by'),
                  label: context.t('cost_centers.reminder.facts.paid_by'),
                  text: item.title,
                  onTap: ref.watch(canProvider('scheduled.view')) ? () => openScheduledItem(context, item.id) : null,
                ),
            ],
          ),
          const SectionGap(),
          if (mayAct) ...[
            AppButton(
              key: const Key('reminder-later'),
              label: context.t('cost_centers.reminder.later.action'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.clock,
              onPressed: busy == null ? () => _act(() => snoozeReminder(context, reminder)) : null,
            ),
            const SizedBox(height: AppSpacing.sm),
          ],
          if (reminder.canUpdate && !isStale) ...[
            AppButton(
              key: const Key('reminder-edit'),
              label: context.t('cost_centers.edit'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.pencil,
              onPressed: busy == null
                  ? () => unawaited(changeReminder(context, reminder, hasDistance: page?.hasFuel ?? false))
                  : null,
            ),
            const SizedBox(height: AppSpacing.sm),
          ],
          if (reminder.canDelete && !isStale) ...[
            AppButton(
              key: const Key('reminder-delete'),
              label: context.t('cost_centers.delete'),
              kind: AppButtonKind.danger,
              icon: LucideIcons.trash2,
              loading: busy == 'delete',
              onPressed: busy == null ? _delete : null,
            ),
            problemAt('delete'),
          ],
        ],
      ],
    );
  }
}
