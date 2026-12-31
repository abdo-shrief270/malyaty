import '../../../app/workspace/choice_screen.dart' show searchable;
import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../../core/text/digits.dart';

/// Where the money of an account is. [key] is the API's value.
enum AccountType {
  cash('cash'),
  bank('bank'),
  wallet('wallet'),
  creditCard('credit_card'),
  custody('custody');

  const AccountType(this.key);

  final String key;

  /// A type of a later version of the API is shown as a bank account rather than not at all.
  static AccountType of(Object? key) => values.firstWhere((type) => type.key == key, orElse: () => bank);

  AccountGroup get group => switch (this) {
    cash || bank => AccountGroup.money,
    wallet => AccountGroup.wallets,
    creditCard => AccountGroup.cards,
    custody => AccountGroup.custody,
  };

  /// What the API takes for `include_in_safe_to_spend` when nobody chose.
  bool get isSpendable => this != creditCard && this != custody;

  /// Money in a hand has no bank and no card number.
  bool get hasInstitution => this != cash && this != custody;
}

/// The parts of the list, in their order.
enum AccountGroup { money, wallets, cards, custody }

/// Who holds the money of a custody: a member of the workspace, by the id of the user.
typedef AccountHolder = ({String id, String name});

/// An account the user may see (`Account` in packages/contracts/openapi/accounts.yaml).
class Account {
  const Account({
    required this.id,
    required this.type,
    required this.name,
    required this.openingBalance,
    required this.openingOn,
    required this.balance,
    this.institution,
    this.lastFour,
    this.isPrivate = false,
    this.holder,
    this.inSafeToSpend = false,
    this.isArchived = false,
    this.canUpdate = false,
    this.canDelete = false,
    this.canArchive = false,
    this.canChangeVisibility = false,
    this.canReconcile = false,
  });

  factory Account.fromJson(Json json) {
    final can = asJson(json['can']);
    final holder = asJson(json['holder']);
    return Account(
      id: asString(json['id']),
      type: AccountType.of(json['type']),
      name: asString(json['name']),
      openingBalance: Money.fromJson(asJson(json['opening_balance'])),
      openingOn: asString(json['opening_on']),
      balance: Money.fromJson(asJson(json['current_balance'])),
      institution: asStringOrNull(json['institution']),
      lastFour: asStringOrNull(json['last_four']),
      isPrivate: json['visibility'] == 'private',
      holder: holder.isEmpty ? null : (id: asString(holder['id']), name: asString(holder['name'])),
      inSafeToSpend: asBool(json['include_in_safe_to_spend']),
      isArchived: asBool(json['is_archived']),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
      canArchive: asBool(can['archive']),
      canChangeVisibility: asBool(can['change_visibility']),
      canReconcile: asBool(can['reconcile']),
    );
  }

  final String id;
  final AccountType type;
  final String name;
  final Money openingBalance;

  /// `YYYY-MM-DD`
  final String openingOn;

  /// What is in it now, in its own currency. On a credit card what is owed, as a negative number. Show it with
  /// `AccountBalance`, which says "you owe" instead of a minus.
  final Money balance;
  final String? institution;
  final String? lastFour;

  /// Only its owner knows that it exists: that is always the signed-in user.
  final bool isPrivate;

  /// Only on a custody.
  final AccountHolder? holder;
  final bool inSafeToSpend;

  /// Kept for what is recorded in it, not offered for anything new.
  final bool isArchived;

  /// Also decides about restoring it.
  final bool canUpdate;
  final bool canDelete;
  final bool canArchive;
  final bool canChangeVisibility;

  /// Whether its balance can be compared with the real one.
  final bool canReconcile;

  String get currency => balance.currency;

  bool get isCard => type == AccountType.creditCard;
}

/// What the accounts in use come to in the base currency, as the API adds them up. Never added up in the app: only the
/// API knows the rates.
class AccountTotals {
  const AccountTotals({
    required this.assets,
    required this.debts,
    required this.net,
    this.isConverted = false,
    this.ratesOn,
    this.missingCurrencies = const [],
  });

  factory AccountTotals.fromJson(Json json) => AccountTotals(
    assets: Money.fromJson(asJson(json['assets'])),
    debts: Money.fromJson(asJson(json['debts'])),
    net: Money.fromJson(asJson(json['net'])),
    isConverted: asBool(json['is_converted']),
    ratesOn: asStringOrNull(json['rates_on']),
    missingCurrencies: asStringList(json['missing_currencies']),
  );

  final Money assets;

  /// Zero or a negative number.
  final Money debts;
  final Money net;
  final bool isConverted;

  /// The day of the oldest rate that was used.
  final String? ratesOn;

  /// Currencies whose accounts are not in the totals.
  final List<String> missingCurrencies;
}

/// Every account the user may see in the workspace, in the order to show them.
class AccountList {
  const AccountList(this.all, {this.totals, this.fromCache = false, this.changed = false});

  final List<Account> all;

  /// Of the accounts in use. Null when a balance changed and the API could not be asked again.
  final AccountTotals? totals;

  /// The last answer the phone saw, shown because the API could not be reached. Display only.
  final bool fromCache;

  /// Something was written since the API added up the [totals].
  final bool changed;

  Account? find(String? id) {
    for (final account in all) {
      if (account.id == id) return account;
    }
    return null;
  }

  List<Account> get inUse => [
    for (final account in all)
      if (!account.isArchived) account,
  ];

  List<Account> get archived => [
    for (final account in all)
      if (account.isArchived) account,
  ];

  /// Whether the total says something: not when the API could convert none of the accounts in use.
  bool get hasTotal => totals != null && inUse.any((account) => !totals!.missingCurrencies.contains(account.currency));

  /// [accounts] by the parts of the list. A part without accounts is left out.
  static Map<AccountGroup, List<Account>> grouped(Iterable<Account> accounts) => {
    for (final group in AccountGroup.values)
      if (accounts.any((account) => account.type.group == group))
        group: [
          for (final account in accounts)
            if (account.type.group == group) account,
        ],
  };

  /// What [query] finds in [accounts]: by name, bank, last digits and currency. An exact name stands first, then names
  /// that start with it.
  static List<Account> search(Iterable<Account> accounts, String query) {
    String key(String text) => searchable(westernDigits(text.trim()));
    final wanted = key(query);
    int? rank(Account account) {
      final name = key(account.name);
      if (name == wanted) return 0;
      if (name.startsWith(wanted)) return 1;
      final texts = [name, key(account.institution ?? ''), account.lastFour ?? '', key(account.currency)];
      return texts.any((text) => text.contains(wanted)) ? 2 : null;
    }

    final found = [for (final account in accounts) (rank: rank(account), account: account)];
    return [
      for (final place in [0, 1, 2])
        for (final entry in found)
          if (entry.rank == place) entry.account,
    ];
  }
}
