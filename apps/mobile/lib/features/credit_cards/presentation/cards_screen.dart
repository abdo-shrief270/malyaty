import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show addAccount;
import '../../projects/projects_feature.dart' show WorkFeed, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show EyeAction, Loading, OfflineNotice, OwnerGuard;
import '../domain/card.dart';
import 'card_screen.dart';
import 'cards_providers.dart';
import 'parts.dart';

/// Opens the cards as a page. It needs `credit_cards.view`.
Future<void> openCards(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const OwnerGuard(child: CardsScreen())));

/// The `cards` entry of the navigation: the credit cards, with what is to pay and by when. Somebody with one card sees
/// that card at once.
class CardsScreen extends ConsumerWidget {
  const CardsScreen({super.key});

  // Another workspace starts anew.
  @override
  Widget build(BuildContext context, WidgetRef ref) => _Cards(key: ValueKey(ref.watch(workOwnerProvider)));
}

class _Cards extends ConsumerWidget {
  const _Cards({super.key});

  /// Nothing else tells this page about the first card.
  Future<void> _add(BuildContext context, WidgetRef ref) async {
    if (await addAccount(context) == null || !context.mounted) return;
    await ref.read(cardFeedLoaderProvider.notifier).refresh();
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final feed = ref.watch(cardFeedProvider);
    if (feed.value?.items case [final only]) return CardPage(only.id, key: ValueKey(only.id));
    void retry() => ref.invalidate(cardFeedLoaderProvider);
    final canAdd = ref.watch(canProvider('accounts.create'));
    return AppPage(
      title: context.t('nav.cards'),
      actions: const [EyeAction()],
      onRefresh: () => ref.read(cardFeedLoaderProvider.notifier).refresh(),
      children: [
        Loading<WorkFeed<CreditCard>>(
          value: feed,
          onRetry: retry,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: retry),
              if (feed.items.isNotEmpty)
                AppListCard(
                  key: const Key('cards'),
                  children: [for (final card in feed.items) CardRow(card, key: ValueKey('card-${card.id}'))],
                )
              // An earlier answer does not know about a card that was added since.
              else if (!feed.fromCache)
                NoCards(onAdd: canAdd ? () => _add(context, ref) : null),
            ],
          ),
        ),
      ],
    );
  }
}
