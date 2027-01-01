import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../transactions/transactions_feature.dart' show isLost;
import '../data/budgets_api.dart';
import '../domain/budget.dart';
import '../domain/plan_draft.dart';
import 'budgets_providers.dart';
import 'parts.dart';

/// Saves [draft], which takes two calls: the way and then what is in it. What is typed stays when one of them fails, and
/// saving again goes on from there. It goes on after its screen was left, but not in another workspace: [isHere] says so.
///
/// Gives the names of the limits of an earlier time that came back with the way.
Future<List<String>> savePlan(ProviderContainer container, PlanDraft draft, {required bool Function() isHere}) async {
  final api = container.read(budgetsApiProvider);
  final changes = container.read(budgetChangesProvider.notifier);

  /// Reads the plan again under what is typed.
  Future<List<PlanRow>> follow() async {
    final (:status, :envelopes) = await api.planRaw();
    return isHere() ? draft.follow(MonthPlan.fromJson(status, envelopes: envelopes)) : const [];
  }

  /// What a try without an answer did, as far as the API can say.
  Future<void> look() async {
    try {
      await follow();
    } on ApiFailure {
      // What is typed stays, and saving again reads it once more.
    }
  }

  Future<void> saveWay() async {
    final targets = draft.isParts ? draft.wantedTargets : null;
    try {
      await changes.setWay(draft.way, targets: targets);
    } on ApiFailure catch (failure) {
      if (!isLost(failure) || !isHere()) rethrow;
      await look();
      if (!draft.hasWay) rethrow;
    }
    draft.mode = draft.way;
    if (targets != null) draft.savedTargets = targets;
  }

  Future<void> saveRows() async {
    final wanted = draft.isLimits ? draft.limitInputs : draft.envelopeInputs;
    if (!draft.isLimits && wanted.isEmpty) return;
    draft.sent = [for (final row in wanted) '${row['category_id']}'];
    try {
      await (draft.isLimits ? changes.saveLimits(wanted) : changes.fillEnvelopes(draft.month, wanted));
    } on ApiFailure catch (failure) {
      if (!isBehind(failure) || !isHere()) rethrow;
      if (failure.code == 'budget_mode') {
        draft
          ..mode = BudgetMode.parse(failure.details['mode'])
          ..isHalf = false;
      }
      await look();
      if (!isLost(failure) || !draft.isSaved) rethrow;
    }
  }

  var back = const <PlanRow>[];
  final switches = !draft.hasWay;
  try {
    if (switches) {
      await saveWay();
      if (!draft.isParts) draft.isHalf = true;
      // What is sent is all the limits there will be, so the ones that are back have to be among them.
      if (draft.isLimits && isHere()) back = await follow();
    }
    if (!draft.isParts && isHere()) await saveRows();
    draft.isHalf = false;
  } finally {
    // The form of a transaction and the home page go by the way.
    if (switches && isHere() && draft.mode == draft.way) {
      try {
        await container.read(capabilitiesLoaderProvider.notifier).refresh();
      } on ApiFailure {
        // They load again with the next thing that needs them.
      }
    }
  }
  return [for (final row in back) row.category.name];
}
