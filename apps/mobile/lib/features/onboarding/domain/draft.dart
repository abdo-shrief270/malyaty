import '../../accounts/accounts_feature.dart' show AccountType;

/// What the workspace will be for: `purpose` in packages/contracts/openapi/onboarding.yaml.
enum Purpose { personal, freelance, business }

enum OnboardingStep { purpose, name, accounts, currency, balances, review }

/// One answer to "where do you keep your money?". [foreign] is an account at a bank in another currency.
enum AccountTile {
  cash('cash', AccountType.cash),
  bank('bank', AccountType.bank),
  wallet('wallet', AccountType.wallet),
  creditCard('credit_card', AccountType.creditCard),
  foreign('foreign', AccountType.bank);

  const AccountTile(this.key, this.type);

  /// Of its texts.
  final String key;
  final AccountType type;
}

/// An account while its questions are being answered.
class DraftAccount {
  const DraftAccount({
    required this.id,
    required this.type,
    this.name,
    this.isForeign = false,
    this.currency,
    this.amount,
    this.belowZero,
    this.isAsked = false,
  });

  final int id;
  final AccountType type;

  /// Null is a name of ours, in the language of the app.
  final String? name;

  /// In another currency than the main one.
  final bool isForeign;

  /// Of a foreign account; null is the one we suggest.
  final String? currency;

  /// Zero or more, in minor units; on a credit card what is owed. Null when nobody said.
  final int? amount;

  /// Somebody wrote that more was taken out than there was in it. Null when it never came up: the question is not asked.
  final bool? belowZero;

  /// The question how much is in it was put, and may have been skipped.
  final bool isAsked;

  AccountTile get tile => isForeign ? AccountTile.foreign : AccountTile.values.firstWhere((tile) => tile.type == type);

  /// As the API has it: what is owed is negative.
  int? get balance => amount == null || (type != AccountType.creditCard && belowZero != true) ? amount : -amount!;

  DraftAccount withCurrency(String code) => _copy(currency: code, amount: amount, isAsked: isAsked);

  /// [isAsked] false asks for it (again): what was typed is no amount.
  DraftAccount withAmount(int? amount, {required bool isAsked}) =>
      _copy(currency: currency, amount: amount, isAsked: isAsked);

  DraftAccount withBelowZero(bool value) =>
      _copy(currency: currency, amount: amount, isAsked: isAsked, belowZero: value);

  DraftAccount _copy({String? currency, int? amount, required bool isAsked, bool? belowZero}) => DraftAccount(
    id: id,
    type: type,
    name: name,
    isForeign: isForeign,
    currency: currency,
    amount: amount,
    belowZero: belowZero ?? this.belowZero,
    isAsked: isAsked,
  );
}

/// The answers of somebody who starts, as they are so far.
class Draft {
  const Draft({
    required this.usual,
    this.purpose,
    this.name = '',
    this.currency,
    this.accounts = const [],
    this.accountsAsked = false,
    this.wasTyped = false,
  });

  /// The API takes no more at once.
  static const maxAccounts = 10;

  /// The likely main currency, before one is chosen.
  final String usual;
  final Purpose? purpose;

  /// Of the company.
  final String name;

  /// The main currency.
  final String? currency;
  final List<DraftAccount> accounts;

  /// The question was put: having none is an answer.
  final bool accountsAsked;

  /// Claude read some of it.
  final bool wasTyped;

  String get main => currency ?? usual;

  String currencyOf(DraftAccount account) =>
      !account.isForeign ? main : account.currency ?? (main == 'USD' ? 'EUR' : 'USD');

  bool get hasOtherCurrencies => accounts.any((account) => currencyOf(account) != main);

  /// The questions for these answers, in order. Only a company is asked for its name.
  List<OnboardingStep> get steps => [
    for (final step in OnboardingStep.values)
      if (step != OnboardingStep.name || purpose == Purpose.business) step,
  ];

  /// The first question without an answer, or the review.
  OnboardingStep get open {
    if (purpose == null) return OnboardingStep.purpose;
    if (purpose == Purpose.business && name.trim().isEmpty) return OnboardingStep.name;
    if (accounts.isEmpty && !accountsAsked) return OnboardingStep.accounts;
    if (currency == null) return OnboardingStep.currency;
    if (accounts.any((account) => account.amount == null && !account.isAsked)) return OnboardingStep.balances;
    return OnboardingStep.review;
  }

  /// Whether a question can be on the screen: everything before it has an answer.
  bool canShow(OnboardingStep step) =>
      steps.contains(step) &&
      steps.indexOf(step) <= steps.indexOf(open) &&
      (step != OnboardingStep.balances || accounts.isNotEmpty);

  /// The question before [step], or null at the first one.
  OnboardingStep? before(OnboardingStep step) {
    final all = steps;
    return all.take(all.indexOf(step)).where(canShow).lastOrNull;
  }

  Draft copyWith({
    Purpose? purpose,
    String? name,
    String? currency,
    List<DraftAccount>? accounts,
    bool? accountsAsked,
  }) => Draft(
    usual: usual,
    purpose: purpose ?? this.purpose,
    name: name ?? this.name,
    currency: currency ?? this.currency,
    accounts: accounts ?? this.accounts,
    accountsAsked: accountsAsked ?? this.accountsAsked,
    wasTyped: wasTyped,
  );

  /// With [change] made to the account [id].
  Draft withAccount(int id, DraftAccount Function(DraftAccount account) change) =>
      copyWith(accounts: [for (final account in accounts) account.id == id ? change(account) : account]);
}

/// The same number of pounds in a currency with other decimals, or null when it does not fit there.
int? sameNumber(int amount, {required int from, required int to}) {
  var scale = 1;
  for (var i = 0; i < (to - from).abs(); i++) {
    scale *= 10;
  }
  if (to < from) return amount % scale == 0 ? amount ~/ scale : null;
  // The largest amount the API takes.
  return amount <= 9007199254740991 ~/ scale ? amount * scale : null;
}
