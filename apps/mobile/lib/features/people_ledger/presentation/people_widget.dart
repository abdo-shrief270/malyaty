import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show LoadError;
import '../domain/people.dart';
import 'lend_screen.dart';
import 'parts.dart';
import 'people_providers.dart';
import 'people_screen.dart';

/// The key of the widget on the home page. Its name is the string `home.widget.<key>`.
const peopleWidgetKey = 'people_balances';

/// The home widget [peopleWidgetKey]: the people with the most open, both ways.
class PeopleWidget extends ConsumerWidget {
  const PeopleWidget({super.key});

  static const _count = 5;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(peopleWidgetProvider);
    final people = loaded.value;
    final seesDues = ref.watch(canProvider('dues.view'));
    // Neither people nor a reason: the API has no data for it, so nothing is claimed.
    if (loaded.hasValue && people == null && seesDues) return const SizedBox.shrink();
    final rows = [for (final balance in people ?? const <PersonBalance>[]) ...balance.sides].take(_count).toList();
    final mayLend = ref.watch(mayLendProvider);
    return Column(
      key: const Key('people-widget'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('home.widget.$peopleWidgetKey'),
          actionLabel: rows.isEmpty ? null : context.t('transactions.recent_all'),
          onAction: rows.isEmpty ? null : () => openPeople(context),
        ),
        const SizedBox(height: AppSpacing.sm),
        if (!seesDues)
          Text(
            context.t('people.widget.unseen'),
            key: const Key('people-unseen'),
            style: AppText.body.copyWith(color: AppColors.muted),
          )
        else if (people == null)
          loaded.hasError
              ? LoadError(loaded.error!, onRetry: () => ref.invalidate(peopleWidgetLoaderProvider))
              : const LoadingBlocks(rows: 3)
        else if (rows.isEmpty)
          EmptyState(
            message: context.t('people.empty.all'),
            actionLabel: mayLend ? context.t('people.lend.open') : null,
            actionIcon: LucideIcons.plus,
            onAction: mayLend ? () => lendMoney(context) : null,
          )
        else
          AppListCard(
            children: [
              for (final row in rows)
                PersonRow(row, key: ValueKey('owes-${row.person.id}-${row.direction.name}'), signed: true),
            ],
          ),
      ],
    );
  }
}
