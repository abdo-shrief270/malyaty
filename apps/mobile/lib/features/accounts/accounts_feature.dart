import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/accounts_providers.dart' show accountsLoaderProvider;
import 'presentation/accounts_screen.dart';
import 'presentation/first_accounts_screen.dart';
import 'presentation/total.dart';

export 'domain/account.dart';
export 'presentation/account_extras.dart' show accountExtrasProvider;
export 'presentation/account_form_screen.dart' show addAccount;
export 'presentation/account_picker.dart';
export 'presentation/account_screen.dart';
export 'presentation/accounts_providers.dart' show accountsLoaderProvider, accountsProvider;
export 'presentation/parts.dart' show AccountBalance, AccountIcon, AccountRow, balanceWords;

/// Accounts and their balances (WP-102): the `accounts` entry of the navigation and the `account_balances` tile on the
/// home screen. A new workspace starts with [FirstAccountsScreen]. Other features import this file for [pickAccount]
/// and the shared [accountsProvider]; after a write that moved balances they call
/// `ref.read(accountsLoaderProvider.notifier).balancesChanged()`. What they add to the screen of an account goes into
/// [accountExtrasProvider]. Comparing a balance with the real one (WP-108) records a transaction, so this feature uses
/// the form parts of the transactions.
final accountsFeature = Feature(
  key: 'accounts',
  strings: const {'ar': accountsAr, 'en': accountsEn},
  screens: {'accounts': (_) => const AccountsScreen()},
  firstStep: (_) => const FirstAccountsScreen(),
  homeWidgets: {'account_balances': (_, _) => const AccountBalancesTile()},
  // Nothing is asked for before some screen asked for it.
  onReturn: (ref) => ref.invalidate(accountsLoaderProvider),
);
