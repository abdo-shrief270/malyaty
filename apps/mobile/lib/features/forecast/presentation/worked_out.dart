import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart'
    show ChosenMark, FieldLabel, Loaded, WorkError, WorkTried, leftWorkMessage, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show Loading, OwnerGuard;
import '../domain/forecast.dart';
import 'forecast_providers.dart';
import 'movements.dart';
import 'words.dart';

/// How the number at the top of the home page is worked out, line by line, and what somebody can change about it.
class WorkedOutCard extends ConsumerWidget {
  const WorkedOutCard({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => AppCard(
    child: Column(
      key: const Key('worked-out'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('forecast.worked_out.title')),
        const SizedBox(height: AppSpacing.sm),
        Loading<Loaded<SafeToSpend>>(
          value: ref.watch(safeProvider),
          onRetry: () => ref.invalidate(safeLoaderProvider),
          builder: (context, answer) => _lines(context, ref, answer),
        ),
      ],
    ),
  );

  Widget _lines(BuildContext context, WidgetRef ref, Loaded<SafeToSpend> answer) {
    final (value: safe, :stale) = answer;
    final words = AheadWords.of(context.strings, ref, today: safe.today, isOld: stale);
    final settings = ref.watch(settingsProvider).value;
    final withCards = ref.watch(canProvider('credit_cards.view'));
    final withGoals = ref.watch(canProvider('goals.view'));
    final now = settings?.value;
    // What counts, in a sentence, for what this workspace has.
    final notes = [
      context.t(safe.until.isIncome ? 'forecast.worked_out.not_before' : 'forecast.worked_out.month_end'),
      if (now != null && withCards)
        context.t(now.isCardInFull ? 'forecast.worked_out.card.full' : 'forecast.worked_out.card.minimum'),
      if (now != null && withGoals)
        context.t(now.withGoals ? 'forecast.worked_out.goals.yes' : 'forecast.worked_out.goals.no'),
    ];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _Line(context.t('forecast.worked_out.now'), safe.inAccounts),
        for (final (:group, :amount) in safe.groups)
          _Line(
            context.strings.maybe('forecast.groups.$group') ?? context.t('forecast.groups.other'),
            Money(-amount.amount, amount.currency),
            key: ValueKey('group-$group'),
          ),
        _Line(
          context.t(safe.isShort ? 'forecast.worked_out.short' : 'forecast.worked_out.sum', {
            'day': words.day(safe.until.on),
          }),
          Money(safe.amount.amount.abs(), safe.amount.currency),
          key: const Key('worked-out-sum'),
          isSum: true,
        ),
        WaitingIncome(safe.waitingIncome, words: words),
        if (safe.missingCurrencies.isNotEmpty) ...[
          const SizedBox(height: AppSpacing.sm),
          StatusText(words.missingText(safe.missingCurrencies)),
        ],
        const SizedBox(height: AppSpacing.sm),
        Text(notes.join(' '), key: const Key('worked-out-notes'), style: AppText.caption),
        // Never from an earlier answer: saving it would bring back what somebody changed since.
        if (now != null && now.canUpdate && !settings!.stale && (withCards || withGoals)) ...[
          const SizedBox(height: AppSpacing.md),
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: AppButton(
              key: const Key('change-settings'),
              label: context.t('forecast.settings.open'),
              icon: LucideIcons.slidersHorizontal,
              kind: AppButtonKind.secondary,
              expand: false,
              onPressed: () => unawaited(
                Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) => OwnerGuard(
                      child: _SettingsForm(now, withCards: withCards, withGoals: withGoals),
                    ),
                  ),
                ),
              ),
            ),
          ),
        ],
      ],
    );
  }
}

class _Line extends StatelessWidget {
  const _Line(this.label, this.amount, {super.key, this.isSum = false});

  final String label;
  final Money amount;
  final bool isSum;

  @override
  Widget build(BuildContext context) => MergeSemantics(
    child: Column(
      children: [
        Padding(
          padding: const EdgeInsetsDirectional.symmetric(vertical: 10),
          child: Row(
            children: [
              Expanded(
                flex: 3,
                child: Text(label, style: isSum ? AppText.rowTitle : AppText.body.copyWith(color: AppColors.muted)),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                flex: 2,
                child: Align(alignment: AlignmentDirectional.centerEnd, child: MoneyText(amount)),
              ),
            ],
          ),
        ),
        if (!isSum) const Divider(),
      ],
    ),
  );
}

/// What counts in "You can spend", for everybody in the workspace.
class _SettingsForm extends ConsumerStatefulWidget {
  const _SettingsForm(this.settings, {required this.withCards, required this.withGoals});

  final ForecastSettings settings;
  final bool withCards;
  final bool withGoals;

  @override
  ConsumerState<_SettingsForm> createState() => _SettingsFormState();
}

class _SettingsFormState extends ConsumerState<_SettingsForm> {
  late bool _isCardInFull = widget.settings.isCardInFull;
  late bool _withGoals = widget.settings.withGoals;
  bool _busy = false;
  Object? _error;

  bool get _isChanged => _isCardInFull != widget.settings.isCardInFull || _withGoals != widget.settings.withGoals;

  Future<void> _save() async {
    if (_busy) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      await ref.read(settingsChangesProvider.notifier).save({
        'card_payment': _isCardInFull ? 'full' : 'minimum',
        'with_goals': _withGoals,
      });
      if (!isHere()) return;
      messages.say(messages.strings.t('common.saved'));
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(leftWorkMessage(messages.strings, failure, tried: WorkTried.save));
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
  Widget build(BuildContext context) => LeaveGuard(
    unsaved: _isChanged,
    saving: _busy,
    child: AppPage(
      title: context.t('forecast.settings.title'),
      bottom: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          WorkError(_error, tried: WorkTried.save),
          AppButton(key: const Key('settings-save'), label: context.t('common.save'), loading: _busy, onPressed: _save),
        ],
      ),
      children: [
        Text(context.t('forecast.settings.text'), style: AppText.body.copyWith(color: AppColors.muted)),
        if (widget.withCards) ...[
          const SectionGap(),
          FieldLabel(context.t('forecast.settings.card.label')),
          AppListCard(
            children: [
              for (final isFull in [true, false])
                Semantics(
                  button: true,
                  selected: isFull == _isCardInFull,
                  inMutuallyExclusiveGroup: true,
                  child: AppListRow(
                    key: ValueKey('card-${isFull ? 'full' : 'minimum'}'),
                    title: context.t(isFull ? 'forecast.settings.card.full' : 'forecast.settings.card.minimum'),
                    trailing: isFull == _isCardInFull ? const ChosenMark() : null,
                    onTap: () => setState(() => _isCardInFull = isFull),
                  ),
                ),
            ],
          ),
        ],
        if (widget.withGoals) ...[
          const SectionGap(),
          AppListCard(
            children: [
              AppSwitchRow(
                key: const Key('settings-goals'),
                title: context.t('forecast.settings.goals'),
                caption: context.t('forecast.settings.goals_hint'),
                value: _withGoals,
                onChanged: (value) => setState(() => _withGoals = value),
              ),
            ],
          ),
        ],
      ],
    ),
  );
}
