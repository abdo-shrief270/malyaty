import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/widgets.dart';
import '../domain/due.dart';
import 'contacts_providers.dart';
import 'due_screen.dart';
import 'parts.dart';
import 'settle_screen.dart';

/// The dues a [query] asks for, a page at a time, for the screen of dues and the one of a contact.
class DueList extends ConsumerWidget {
  const DueList({super.key, required this.query, required this.empty, this.above});

  final DueQuery query;

  /// The sentence when there are none.
  final String empty;

  /// What stands between the notice and the rows: the totals.
  final Widget? Function(BuildContext context, DueTotals totals)? above;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    void retry() => ref.invalidate(dueFeedLoaderProvider(query));
    return Loading<Feed<Due>>(
      value: ref.watch(dueFeedProvider(query)),
      onRetry: retry,
      builder: (context, feed) => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (feed.fromCache) OfflineNotice(onRetry: retry),
          if (feed.totals case final totals?) ?above?.call(context, totals),
          if (feed.items.isEmpty)
            EmptyState(message: empty)
          else
            AppListCard(
              children: [
                for (final due in feed.items)
                  DueRow(
                    key: ValueKey('due-${due.id}'),
                    due: due,
                    withContact: query.contactId == null,
                    onTap: () => openDue(context, due.id),
                    onSettle: due.canSettle ? () => settleDue(context, due) : null,
                  ),
              ],
            ),
          MoreButton(feed: feed, onMore: () => ref.read(dueFeedLoaderProvider(query).notifier).loadMore()),
        ],
      ),
    );
  }
}
