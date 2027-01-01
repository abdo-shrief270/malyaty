import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show MoreButton, WorkFeed;
import '../../transactions/transactions_feature.dart' show EyeAction, Loading, OfflineNotice;
import '../domain/holding.dart';
import 'holding_screen.dart';
import 'holding_words.dart';
import 'holdings_providers.dart';
import 'parts.dart';
import 'saving.dart';

/// Opens what is owned, one by one: of one [type], or what was sold or came to its end.
Future<void> openHoldings(BuildContext context, {HoldingType? type, bool isArchived = false}) =>
    openOwned<void>(context, _Holdings((type: type, isArchived: isArchived)));

class _Holdings extends ConsumerWidget {
  const _Holdings(this.query);

  final HoldingQuery query;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = HoldingWords.of(context, ref);
    void retry() => ref.invalidate(holdingFeedLoaderProvider(query));
    return AppPage(
      title: query.isArchived
          ? context.t('worth.list.ended')
          : query.type == null
          ? context.t('worth.list.all')
          : typesTitle(context.strings, query.type!),
      actions: const [EyeAction()],
      onRefresh: () => ref.read(holdingFeedLoaderProvider(query).notifier).refresh(),
      children: [
        Loading<WorkFeed<Holding>>(
          value: ref.watch(holdingFeedProvider(query)),
          onRetry: retry,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: retry),
              if (feed.items.isEmpty)
                EmptyState(message: context.t(query.isArchived ? 'worth.list.ended_empty' : 'worth.list.empty'))
              else
                AppListCard(
                  children: [
                    for (final holding in feed.items)
                      WorthRow(
                        key: ValueKey('holding-${holding.id}'),
                        icon: holdingIcon(holding.type.name),
                        name: holding.name,
                        about: [words.about(holding)],
                        amount: holding.worth.amount,
                        other: holding.worth.base,
                        isPrivate: holding.isPrivate,
                        onTap: () => openHolding(context, holding.id),
                      ),
                  ],
                ),
              MoreButton(feed: feed, onMore: ref.read(holdingFeedLoaderProvider(query).notifier).loadMore),
            ],
          ),
        ),
      ],
    );
  }
}
