import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart' show AccountType;
import 'package:malyaty/features/onboarding/domain/draft.dart';

void main() {
  const cash = DraftAccount(id: 1, type: AccountType.cash);
  const empty = Draft(usual: 'EGP');

  test('the first question without an answer is the next one', () {
    expect(empty.open, OnboardingStep.purpose);
    final company = empty.copyWith(purpose: Purpose.business);
    expect(company.open, OnboardingStep.name);
    expect(company.steps, hasLength(6));
    var draft = empty.copyWith(purpose: Purpose.personal);
    expect(draft.steps, hasLength(5));
    expect(draft.open, OnboardingStep.accounts);
    // None is an answer too, and then there are no amounts to ask for.
    final none = draft.copyWith(accountsAsked: true, currency: 'EGP');
    expect(none.open, OnboardingStep.review);
    expect(none.canShow(OnboardingStep.balances), isFalse);
    expect(none.before(OnboardingStep.review), OnboardingStep.currency);

    draft = draft.copyWith(accounts: [cash]);
    expect(draft.open, OnboardingStep.currency);
    draft = draft.copyWith(currency: 'EGP');
    expect(draft.open, OnboardingStep.balances);
    expect(draft.canShow(OnboardingStep.review), isFalse);
    expect(draft.withAccount(1, (a) => a.withAmount(0, isAsked: false)).open, OnboardingStep.review);
    expect(draft.withAccount(1, (a) => a.withAmount(null, isAsked: true)).open, OnboardingStep.review);
    expect(empty.before(OnboardingStep.purpose), isNull);
  });

  test('what is owed is negative, and so is what somebody said to be below zero', () {
    DraftAccount account(AccountType type, {bool? belowZero}) =>
        DraftAccount(id: 1, type: type, amount: 500, belowZero: belowZero);
    expect(account(AccountType.creditCard).balance, -500);
    expect(account(AccountType.bank).balance, 500);
    expect(account(AccountType.bank, belowZero: true).balance, -500);
    expect(account(AccountType.bank, belowZero: true).withBelowZero(false).balance, 500);
    expect(cash.balance, isNull);
  });

  test('an account keeps the currency it was given, also when it becomes the main one', () {
    const suggested = DraftAccount(id: 1, type: AccountType.bank, isForeign: true);
    const given = DraftAccount(id: 2, type: AccountType.bank, isForeign: true, currency: 'USD');
    final draft = empty.copyWith(accounts: [suggested, given]);
    expect([for (final account in draft.accounts) draft.currencyOf(account)], ['USD', 'USD']);
    expect(draft.hasOtherCurrencies, isTrue);
    final dollars = draft.copyWith(currency: 'USD');
    expect([for (final account in dollars.accounts) dollars.currencyOf(account)], ['EUR', 'USD']);
    expect(dollars.copyWith(accounts: [given]).hasOtherCurrencies, isFalse);
  });

  test('the same number in a currency with other decimals', () {
    expect(sameNumber(150000, from: 2, to: 3), 1500000);
    expect(sameNumber(1500000, from: 3, to: 2), 150000);
    expect(sameNumber(1505, from: 3, to: 2), isNull);
    expect(sameNumber(9007199254740991, from: 0, to: 2), isNull);
  });
}
