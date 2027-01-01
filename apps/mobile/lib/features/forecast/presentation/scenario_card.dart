import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show Loaded, isolate;
import '../../transactions/transactions_feature.dart' show Loading, OfflineNotice;
import '../domain/forecast.dart';
import '../domain/scenario.dart';
import 'forecast_providers.dart';
import 'scenario_form_screen.dart';
import 'words.dart';

/// "What if?": what the member tried and kept. One at a time can be in the chart above; only they see them.
class ScenarioCard extends ConsumerWidget {
  const ScenarioCard({
    super.key,
    required this.scenarios,
    required this.months,
    required this.forecast,
    required this.chosenId,
    required this.onChoose,
  });

  final AsyncValue<Loaded<List<Scenario>>> scenarios;
  final int months;

  /// What is tried stands on it. Without it there is nothing to open a form with.
  final Loaded<Forecast>? forecast;
  final String? chosenId;
  final ValueChanged<String?> onChoose;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    void retry() => ref.invalidate(scenariosLoaderProvider(months));
    final forecast = this.forecast;
    final today = todayFor(ref, forecast?.value.today ?? '', isOld: forecast?.stale ?? true);

    Future<void> open(Scenario? scenario) async {
      final saved = await tryScenario(
        context,
        scenario: scenario,
        currency: forecast!.value.inAccounts.currency,
        today: today,
        months: months,
      );
      if (saved != null && context.mounted) onChoose(saved);
    }

    return AppCard(
      key: const Key('what-if'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SectionTitle(title: context.t('planning.title')),
          Text(context.t('planning.text'), style: AppText.caption),
          const SizedBox(height: AppSpacing.sm),
          Loading<Loaded<List<Scenario>>>(
            value: scenarios,
            rows: 2,
            onRetry: retry,
            builder: (context, answer) {
              final (value: all, :stale) = answer;
              final words = AheadWords.of(context.strings, ref, today: today, isOld: stale);
              return Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  if (stale) OfflineNotice(onRetry: retry),
                  if (all.isEmpty)
                    Text(
                      context.t('planning.empty'),
                      key: const Key('no-scenarios'),
                      style: AppText.body.copyWith(color: AppColors.muted),
                    ),
                  for (final (index, scenario) in all.indexed) ...[
                    if (index > 0) const Divider(),
                    _ScenarioRow(
                      scenario,
                      key: ValueKey('scenario-${scenario.id}'),
                      words: words,
                      isChosen: scenario.id == chosenId,
                      onChoose: (isOn) => onChoose(isOn ? scenario.id : null),
                      // Never with an earlier answer: saving it would bring back what was changed since.
                      onOpen: stale || forecast == null ? null : () => unawaited(open(scenario)),
                    ),
                  ],
                  if (forecast != null && ref.watch(canProvider('planning.create'))) ...[
                    const SizedBox(height: AppSpacing.md),
                    AppButton(
                      key: const Key('try-else'),
                      label: context.t(all.isEmpty ? 'planning.try_first' : 'planning.try_else'),
                      icon: LucideIcons.plus,
                      kind: AppButtonKind.secondary,
                      expand: false,
                      onPressed: () => unawaited(open(null)),
                    ),
                  ],
                ],
              );
            },
          ),
        ],
      ),
    );
  }
}

class _ScenarioRow extends StatelessWidget {
  const _ScenarioRow(
    this.scenario, {
    super.key,
    required this.words,
    required this.isChosen,
    required this.onChoose,
    required this.onOpen,
  });

  final Scenario scenario;
  final AheadWords words;
  final bool isChosen;
  final ValueChanged<bool> onChoose;
  final VoidCallback? onOpen;

  @override
  Widget build(BuildContext context) {
    final Scenario(:name, :outcome, :only) = scenario;
    final caption = [
      // "from February" says what the name often leaves out.
      if (only case ChangeItem(:final from)) context.t('planning.from', {'month': words.month(from)}),
      if (outcome != null) ...words.outcomeLines(outcome, size: scenario.changes.length),
    ].join(' · ');
    final isolated = {'name': isolate(name)};
    return Padding(
      padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.sm),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(name, style: AppText.rowTitle),
                if (caption.isNotEmpty) Text(caption, style: AppText.caption),
              ],
            ),
          ),
          if (onOpen != null && (scenario.canUpdate || scenario.canDelete))
            AppIconButton(
              key: ValueKey('scenario-change-${scenario.id}'),
              icon: LucideIcons.pencil,
              label: context.t('planning.change_of', isolated),
              onPressed: onOpen,
            ),
          const SizedBox(width: AppSpacing.xs),
          Semantics(
            label: context.t('planning.show_of', isolated),
            child: Switch(key: ValueKey('scenario-switch-${scenario.id}'), value: isChosen, onChanged: onChoose),
          ),
        ],
      ),
    );
  }
}
