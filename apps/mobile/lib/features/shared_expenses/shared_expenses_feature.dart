import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import '../contacts/contacts_feature.dart' show dueOriginsProvider;
import '../people_ledger/people_ledger_feature.dart' show splitCostProvider;
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/split_form_screen.dart';
import 'presentation/split_screen.dart';
import 'presentation/splits_screen.dart';

export 'presentation/split_form_screen.dart' show splitCost, splitEntry;
export 'presentation/split_screen.dart' show openSplit;
export 'presentation/splits_screen.dart' show openSplits;

/// Costs paid for several people (WP-203): the `shared_expenses` entry of the navigation and the quick action
/// `shared_expense.create`. What the others owe is kept as dues, so their payments are in `contacts`, and a part among
/// the dues leads here. Other features import this file for [openSplit], [openSplits], [splitCost] and [splitEntry]. The
/// lists follow the dues and the transactions, so nobody has to tell them about a change.
final sharedExpensesFeature = Feature(
  key: 'shared_expenses',
  strings: const {'ar': splitsAr, 'en': splitsEn},
  screens: {'shared_expenses': (_) => const SplitsScreen()},
  quickActions: {
    'shared_expense.create': QuickAction(
      icon: LucideIcons.split,
      labelKey: 'splits.add',
      onSelected: (context, _) => unawaited(splitCost(context)),
    ),
  },
  onStart: _addLinks,
);

void _addLinks(WidgetRef ref) {
  ref.read(splitCostProvider.notifier).handIn((context) => unawaited(splitCost(context)));
  ref.read(dueOriginsProvider.notifier).add('shared_expense', (
    labelKey: 'splits.open',
    permission: 'shared_expenses.view',
    open: (context, id) => unawaited(openSplit(context, id)),
  ));
}
