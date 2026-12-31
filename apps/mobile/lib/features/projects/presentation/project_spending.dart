import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart';
import '../domain/project.dart';

/// The newest expenses of a project, as far as the member may see them, with the way to all its transactions. A new one
/// can be added where an expense takes a project. It needs `transactions.view`.
class ProjectSpending extends ConsumerWidget {
  const ProjectSpending({super.key, required this.project});

  final Project project;

  static const _count = 3;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final Named named = (id: project.id, name: project.name);
    // Always the same question, whatever the project is called by now.
    final query = TransactionQuery(
      project: (id: project.id, name: ''),
      type: TransactionType.expense,
      status: TransactionStatus.recorded,
    );
    final feed = ref.watch(transactionFeedProvider(query));
    final takes = ref.watch(capabilitiesProvider).value?.field('transaction.project') ?? false;
    final canAdd = takes && ref.watch(canProvider('transactions.create'));
    void add() => addTransaction(context, project: project.id);
    final hasSome = feed.value?.items.isNotEmpty ?? false;
    return Column(
      key: const Key('project-spending'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const SectionGap(factor: 1.5),
        SectionTitle(
          title: context.t('projects.spent.title'),
          actionLabel: canAdd ? context.t('projects.spent.add') : null,
          onAction: canAdd ? add : null,
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<Feed<Transaction>>(
          value: feed,
          rows: 2,
          onRetry: () => ref.invalidate(transactionFeedLoaderProvider(query)),
          builder: (context, feed) => feed.items.isEmpty
              ? Text(context.t('projects.spent.empty'), style: AppText.body.copyWith(color: AppColors.muted))
              : AppListCard(
                  children: [
                    for (final entry in feed.items.take(_count))
                      RecordRow(
                        key: ValueKey('spent-${entry.id}'),
                        title: _title(context, entry),
                        lines: [
                          Text(
                            '${dayName(context, entry.day, todayOnPhone(ref))} · ${entry.account.name}',
                            style: AppText.caption,
                          ),
                        ],
                        amount: MoneyText(_partOf(entry), sign: MoneySign.none),
                        onTap: () => openTransaction(context, entry.id),
                      ),
                  ],
                ),
        ),
        // What came in for the project is there too, so the way there is not only for expenses.
        if (hasSome)
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: AppButton(
              key: const Key('project-transactions'),
              label: context.t('projects.spent.see_all'),
              kind: AppButtonKind.text,
              expand: false,
              onPressed: () => openTransactions(context, TransactionQuery(project: named)),
            ),
          ),
      ],
    );
  }

  String _title(BuildContext context, Transaction entry) {
    final description = entry.description?.trim() ?? '';
    if (description.isNotEmpty) return description;
    return entry.categories.firstOrNull?.name ?? context.t('projects.spent.no_name');
  }

  /// Of a split one only the parts for this project.
  Money _partOf(Transaction entry) => Money(
    [
      for (final line in entry.lines)
        if (line.projectId == project.id) line.amount.amount,
    ].fold(0, (sum, amount) => sum + amount),
    entry.amount.currency,
  );
}
