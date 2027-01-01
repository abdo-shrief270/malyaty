import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart' show IconData;

import '../../app/feature.dart';
import 'domain/transaction.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/entry_form_screen.dart';
import 'presentation/links.dart';
import 'presentation/recent_transactions.dart';
import 'presentation/transactions_providers.dart' show transactionChangesProvider;
import 'presentation/transactions_screen.dart';

export 'domain/transaction.dart'
    show
        Named,
        Transaction,
        TransactionQuery,
        TransactionStatus,
        TransactionType,
        TypedRate,
        firstEntryDay,
        lastEntryDay,
        maxDescription,
        maxEntryAmount;
export 'presentation/entry_form_screen.dart' show addTransaction, moveMoneyInto;
export 'presentation/entry_links.dart'
    show EntryHolder, EntryPart, EntrySplitter, entryHoldersProvider, entrySplitterProvider;
export 'presentation/entry_cost_centers.dart' show entryCostCentersDoorProvider, pickedCostCentersProvider;
export 'presentation/entry_projects.dart' show EntryProjects, entryProjectsDoorProvider;
export 'presentation/parts.dart'
    show
        EntryRow,
        EyeAction,
        FieldProblem,
        FilterChips,
        FilterChoice,
        LoadError,
        Loading,
        OfflineNotice,
        OwnerGuard,
        PickRow,
        PrivateNote,
        RecordRow,
        RoundIcon,
        Segments,
        UnsureNotice,
        dayName,
        entryTitle,
        isLost,
        mayBeRecorded,
        partError,
        searchPause,
        todayOnPhone;
export 'presentation/rate_part.dart' show RatePart, UnitPrice;
export 'presentation/transaction_screen.dart';
export 'presentation/transactions_providers.dart'
    show
        Feed,
        OnceKey,
        RecordChange,
        baseCurrencyProvider,
        lastAccountProvider,
        transactionChangesProvider,
        transactionFeedLoaderProvider,
        transactionFeedProvider;
export 'presentation/transactions_screen.dart' show openTransactions;

/// Transactions and templates (WP-106): the `transactions` entry of the navigation, three quick actions and the
/// `recent_transactions` widget. The screens of an account and of a contact get the way to their transactions. Other features import this file for [addTransaction], `openTransaction` and
/// [openTransactions]. After a write of their own that records or changes a transaction they call
/// `ref.read(transactionChangesProvider.notifier).reload()`, and every list follows.
final transactionsFeature = Feature(
  key: 'transactions',
  strings: const {'ar': transactionsAr, 'en': transactionsEn},
  screens: {'transactions': (_) => const TransactionsScreen()},
  homeWidgets: {'recent_transactions': (_, _) => const RecentTransactions()},
  quickActions: {
    'transaction.expense': _action(TransactionType.expense, LucideIcons.arrowUpRight),
    'transaction.income': _action(TransactionType.income, LucideIcons.arrowDownLeft),
    'transaction.transfer': _action(TransactionType.transfer, LucideIcons.arrowLeftRight),
  },
  onStart: addTransactionLinks,
  // The lists of other features that follow the transactions load again with them.
  onReturn: (ref) => ref.read(transactionChangesProvider.notifier).reload(),
  icons: const {'arrow-left-right': LucideIcons.arrowLeftRight},
);

QuickAction _action(TransactionType type, IconData icon) => QuickAction(
  icon: icon,
  labelKey: 'transactions.type.${type.name}',
  onSelected: (context, _) => addTransaction(context, type: type),
);
