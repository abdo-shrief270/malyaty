import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart' show BuildContext;

import '../../app/feature.dart';
import '../contacts/contacts_feature.dart' show dueOriginsProvider;
import '../transactions/transactions_feature.dart' show EntryHolder, EntryPart, Transaction, entryHoldersProvider;
import 'data/people_api.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/lend_screen.dart';
import 'presentation/loan_screen.dart';
import 'presentation/people_providers.dart';
import 'presentation/people_screen.dart';
import 'presentation/people_widget.dart';

export 'domain/people.dart' show AccountName, accountNameOf;
export 'presentation/lend_screen.dart' show lendMoney;
export 'presentation/loan_screen.dart' show openLoan;
export 'presentation/money_from.dart' show MoneyFrom;
export 'presentation/parts.dart';
export 'presentation/people_providers.dart' show peopleMoneyMoved;
export 'presentation/people_screen.dart' show openPeople;

/// Money between people (WP-203): the `people` entry of the navigation, the `people_balances` widget and the quick action
/// `loan.create`. What is owed is kept as dues, so a payment and everything else about one person are in `contacts`, and a
/// loan among the dues leads here. Other features import this file for [openPeople], [openLoan] and [lendMoney]. The
/// lists follow the dues and the transactions, so nobody has to tell them about a change.
final peopleLedgerFeature = Feature(
  key: 'people_ledger',
  strings: const {'ar': peopleAr, 'en': peopleEn},
  screens: {'people': (_) => const PeopleScreen()},
  homeWidgets: {peopleWidgetKey: (_, _) => const PeopleWidget()},
  quickActions: {
    'loan.create': QuickAction(
      icon: LucideIcons.handshake,
      labelKey: 'people.lend.open',
      onSelected: (context, _) => unawaited(lendMoney(context)),
    ),
  },
  onStart: _addLinks,
);

void _addLinks(WidgetRef ref) {
  ref.read(dueOriginsProvider.notifier).add('loan', (
    labelKey: 'people.loan.open',
    permission: 'people_ledger.view',
    open: (context, id) => unawaited(openLoan(context, id)),
  ));
  ref.read(entryHoldersProvider.notifier).add('people_ledger', const _LoanOfEntry());
}

/// A transaction does not say which loan it is of, only with whom: it is looked for among theirs.
class _LoanOfEntry implements EntryHolder {
  const _LoanOfEntry();

  @override
  String get labelKey => 'people.loan.open';

  /// It is neither spending nor income.
  @override
  String? headingOf(Transaction entry) => entry.isIncoming ? 'people.loan.amount.borrowed' : 'people.loan.amount.lent';

  @override
  Set<EntryPart> get keeps => const {EntryPart.type, EntryPart.account, EntryPart.amount, EntryPart.contact};

  @override
  bool isSeen(WidgetRef ref, Transaction entry) => entry.contact != null && ref.watch(seesPeopleProvider);

  @override
  Future<String?> find(WidgetRef ref, Transaction entry, {required bool Function() goOn}) =>
      ref.read(peopleApiProvider).loanOfTransaction(entry.id, contactId: entry.contact!.id, goOn: goOn);

  @override
  void open(BuildContext context, String id) => unawaited(openLoan(context, id));
}
