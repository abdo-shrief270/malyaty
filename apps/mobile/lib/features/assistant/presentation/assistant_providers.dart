import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/session/session_providers.dart';
import '../../accounts/accounts_feature.dart' show accountsLoaderProvider;
import '../../ai/ai_feature.dart' show claudeProvider;
import '../../attachments/attachments_feature.dart' show attachmentSourceProvider, fileCopiesProvider;
import '../../categories/categories_feature.dart' show categoriesLoaderProvider;
import '../../contacts/contacts_feature.dart' show contactsChangesProvider;
import '../../cost_centers/cost_centers_feature.dart' show costCenterChangesProvider;
import '../../holdings/holdings_feature.dart' show holdingChangesProvider;
import '../../invoicing/invoicing_feature.dart' show invoicesChangesProvider;
import '../../projects/projects_feature.dart' show projectChangesProvider;
import '../../scheduled/scheduled_feature.dart' show scheduledChangesProvider;
import '../../time_tracking/time_tracking_feature.dart' show timeChangesProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../../zakat/zakat_feature.dart' show zakatChangesProvider;
import '../data/assistant_api.dart';
import '../data/phone_photos.dart';
import '../domain/chat_photo.dart';
import '../domain/insight.dart';

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

/// Whose chats these are: a user in one workspace.
final assistantOwnerProvider = Provider<String>(
  (ref) => CapabilitiesLoader.owner(ref.watch(_userIdProvider), ref.watch(currentWorkspaceIdProvider)),
);

/// The phone's camera and photos. Null where the app has none. The source of `attachments` is asked for although it picks
/// other files: with it the phone's own photo picker is switched on.
final chatPhotosProvider = Provider<ChatPhotos?>((ref) {
  if (ref.watch(attachmentSourceProvider) == null) return null;
  final copies = ref.watch(fileCopiesProvider);
  return PhonePhotos(prepare: copies.ready, deleteCopies: copies.deletePackageCopies);
});

/// To call once a card was approved. A card can change anything, so everything that other screens keep is asked for again,
/// and each of them does it when it is shown. A feature that keeps records of its own on the phone adds a line here.
///
/// It is no method of a screen: the answer may come after the screen was left.
final recordsChangedProvider = Provider<void Function()>(
  (ref) => () {
    ref.read(transactionChangesProvider.notifier).reload();
    ref.read(contactsChangesProvider.notifier).reload();
    ref.read(projectChangesProvider.notifier).reload();
    ref.read(timeChangesProvider.notifier).reload();
    ref.read(invoicesChangesProvider.notifier).reload();
    ref.read(scheduledChangesProvider.notifier).reload();
    ref.read(holdingChangesProvider.notifier).reload();
    ref.read(zakatChangesProvider.notifier).reload();
    ref.read(costCenterChangesProvider.notifier).reload();
    ref.read(accountsLoaderProvider.notifier).balancesChanged();
    ref
      ..invalidate(categoriesLoaderProvider)
      // The name of the workspace, and the features that a card can switch on and off.
      ..invalidate(workspacesLoaderProvider)
      ..invalidate(capabilitiesLoaderProvider);
  },
);

/// What Claude wrote about the month worth looking at.
class InsightLoader extends AsyncNotifier<Owned<Insight>> {
  @override
  Future<Owned<Insight>> build() async {
    final owner = ref.watch(assistantOwnerProvider);
    // Taking the agreement back deletes it.
    ref
      ..listen(claudeProvider, (before, now) {
        if ((before?.value?.hasAgreed ?? false) && now.value?.hasAgreed == false) ref.invalidateSelf();
      })
      // Pulling the home screen down loads the capabilities again: this follows.
      ..listen(capabilitiesProvider, (before, now) {
        if (before?.value != null && now.value != null && !identical(before!.value, now.value)) ref.invalidateSelf();
      });
    return (owner: owner, value: await ref.read(assistantApiProvider).insight());
  }

  /// Has Claude look at [month].
  Future<void> ask(String month) => _load((api) => api.askInsight(month));

  /// What is there now about [month].
  Future<void> look(String month) => _load((api) => api.insight(month));

  Future<void> _load(Future<Insight> Function(AssistantApi api) send) async {
    final owner = ref.read(assistantOwnerProvider);
    final insight = await send(ref.read(assistantApiProvider));
    if (ref.mounted && ref.read(assistantOwnerProvider) == owner) state = AsyncData((owner: owner, value: insight));
  }
}

final insightLoaderProvider = AsyncNotifierProvider.autoDispose<InsightLoader, Owned<Insight>>(InsightLoader.new);

/// The insight for the home screen: never another member's or another workspace's.
final insightProvider = Provider.autoDispose<AsyncValue<Insight>>((ref) {
  final loaded = ref.watch(insightLoaderProvider);
  final last = loaded.value;
  if (last != null && last.owner == ref.watch(assistantOwnerProvider)) return AsyncData(last.value);
  return loaded.hasError && !loaded.isLoading
      ? AsyncError(loaded.error!, loaded.stackTrace!)
      : const AsyncLoading<Insight>();
});
