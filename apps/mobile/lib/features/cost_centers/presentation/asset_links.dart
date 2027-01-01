import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart' show BuildContext;

import '../../transactions/transactions_feature.dart' show EntryProjects, Named, entryCostCentersDoorProvider;
import 'asset_screen.dart';
import 'cost_center_picker.dart';
import 'cost_centers_providers.dart';

/// Lets transactions name the car or the other thing they are a cost of, pick one and lead to it.
void addAssetLinks(WidgetRef ref) => ref.read(entryCostCentersDoorProvider.notifier).use(const _EntryCostCenters());

class _EntryCostCenters implements EntryProjects {
  const _EntryCostCenters();

  @override
  Future<Named?> pick(BuildContext context, {String? currentId}) async {
    final picked = await pickCostCenter(context, currentId: currentId);
    return picked == null ? null : (id: picked.id, name: picked.name);
  }

  @override
  void open(BuildContext context, String id) => openAsset(context, id);

  @override
  String? nameOf(WidgetRef ref, String id) {
    final loaded = ref.watch(costCenterProvider(id));
    return loaded.value?.value.name ?? (loaded.hasError ? '' : null);
  }
}
