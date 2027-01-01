import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/session/session_providers.dart';
import 'entry_projects.dart';

/// What cars and other things with running costs do for transactions: the same as projects do. Null until they hand
/// themselves in with `use`, from the `onStart` of their `Feature`.
final entryCostCentersDoorProvider = NotifierProvider<EntryProjectsDoor, EntryProjects?>(EntryProjectsDoor.new);

/// The things a cost can be for and a list can be narrowed to, or null for whoever may not see them.
final entryCostCentersProvider = Provider<EntryProjects?>(
  (ref) => ref.watch(canProvider('cost_centers.view')) ? ref.watch(entryCostCentersDoorProvider) : null,
);

/// [entryCostCentersProvider] where the forms ask what an expense is for.
final pickedCostCentersProvider = Provider<EntryProjects?>((ref) {
  final asks = ref.watch(capabilitiesProvider).value?.field('transaction.cost_center') ?? false;
  return asks ? ref.watch(entryCostCentersProvider) : null;
});
