import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show Loading;
import 'cards_providers.dart';
import 'cards_screen.dart';
import 'parts.dart';

/// The home widget `card_due`: the cards with something to pay, the first day first.
class CardsDueWidget extends ConsumerWidget {
  const CardsDueWidget({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(cardsDueProvider);
    // The API has nothing for it: the member may not see it any more.
    if (loaded.hasValue && loaded.value == null) return const SizedBox.shrink();
    return Column(
      key: const Key('cards-due'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('cards.widget.title'),
          actionLabel: context.t('cards.title'),
          onAction: () => openCards(context),
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<CardsDue?>(
          value: loaded,
          rows: 1,
          onRetry: () => ref.invalidate(cardsDueLoaderProvider),
          builder: (context, due) => due!.cards.isEmpty
              ? EmptyState(message: context.t('cards.widget.empty'))
              : Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    AppListCard(
                      children: [for (final card in due.cards) CardRow(card, key: ValueKey('due-${card.id}'))],
                    ),
                    if (due.count > due.cards.length)
                      Padding(
                        padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
                        child: Text(
                          context.t('cards.widget.more', {'count': due.count - due.cards.length}),
                          key: const Key('cards-due-more'),
                          style: AppText.caption,
                        ),
                      ),
                  ],
                ),
        ),
      ],
    );
  }
}
