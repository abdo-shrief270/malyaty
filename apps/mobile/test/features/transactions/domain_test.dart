import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/money/money.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart' show Account;
import 'package:malyaty/features/transactions/domain/entry_draft.dart';
import 'package:malyaty/features/transactions/domain/transaction.dart';
import 'package:malyaty/features/transactions/presentation/rate_part.dart';

import 'support.dart';

void main() {
  Transaction read(Map<String, dynamic> json) => Transaction.fromJson(json);

  test('a status or a type the app does not know never passes for money that moved', () {
    expect(read(entryJson('a')..['status'] = 'from_the_future').status, TransactionStatus.waiting);
    expect(read(entryJson('a')).status, TransactionStatus.recorded);
  });

  test('the largest amount of the contract stays exact', () {
    const largest = 9007199254740991;
    final entry = read(entryJson('a', amount: largest));
    expect(entry.amount.amount, largest);
    expect(EntryDraft.of(entry).fields(base: 'EGP')['amount'], {'amount': largest, 'currency': 'EGP'});
  });

  test('what is unchanged is not sent, also of a transfer opened from its second side', () {
    final [out, income] = transferJson().map(read).toList();
    for (final side in [out, income]) {
      final draft = EntryDraft.of(side);
      expect((draft.account!.id, draft.to!.id), ('salary', 'cash'));
      expect(draft.changedFrom(EntryDraft.of(side), base: 'EGP'), isEmpty);
    }
  });

  test('a new amount between two currencies brings what arrives with it', () {
    final json = transferJson().first
      ..['counterpart'] = {'is_hidden': false, 'transaction_id': 'x', 'account': dollars, 'amount': money(2000, 'USD')};
    final draft = EntryDraft.of(read(json))..amount = const Money(120000, 'EGP');
    expect(draft.changedFrom(EntryDraft.of(read(json)), base: 'EGP'), {
      'amount': money(120000),
      'received': money(2000, 'USD'),
    });
  });

  test('a rate is asked for only when nothing else says it', () {
    DraftAccount account(String currency) => DraftAccount.of(_account(currency));
    final draft = EntryDraft(type: TransactionType.expense)..account = account('USD');
    expect(draft.foreignTo('EGP'), 'USD');
    expect(draft.foreignTo('USD'), isNull);
    draft
      ..type = TransactionType.transfer
      ..to = account('EGP');
    expect(draft.foreignTo('EGP'), isNull);
    draft.to = account('KWD');
    expect(draft.foreignTo('EGP'), 'USD');
  });

  test('a filter shows what fits it before the API answers', () {
    final entry = read(entryJson('a', day: '2026-12-10', amount: 5000));
    for (final (query, fits) in [
      (const TransactionQuery(), true),
      (const TransactionQuery(search: 'الفريق'), true),
      (const TransactionQuery(search: 'إيجار'), false),
      (const TransactionQuery(status: TransactionStatus.waiting), false),
      (const TransactionQuery(type: TransactionType.expense, from: '2026-12-10', to: '2026-12-10'), true),
      (const TransactionQuery(from: '2026-12-11'), false),
      (const TransactionQuery(withoutCategory: true), false),
      (const TransactionQuery(category: (id: 'food', name: 'الطعام')), true),
      (const TransactionQuery(amount: (currency: 'EGP', least: 5000, most: 5000)), true),
      (const TransactionQuery(amount: (currency: 'USD', least: null, most: null)), false),
    ]) {
      expect(query.matches(entry), fits, reason: '${query.parameters}');
    }
    expect(const TransactionQuery().matches(read(entryJson('a', status: 'void'))), isFalse);
  });

  test('what one unit cost is said the way it is one or more', () {
    int exponentOf(String currency) => const {'JPY': 0, 'KWD': 3}[currency] ?? 2;
    String? price(Money sent, Money received) {
      final rate = unitPrice(sent, received, exponentOf);
      return rate == null ? null : '1 ${rate.base} = ${rate.number} ${rate.quote}';
    }

    expect(price(const Money(542300, 'EGP'), const Money(10000, 'USD')), startsWith('1 USD = 54.23'));
    expect(price(const Money(10000, 'USD'), const Money(542300, 'EGP')), startsWith('1 USD = 54.23'));
    expect(price(const Money(1000, 'KWD'), const Money(17685, 'EGP')), startsWith('1 KWD = 176.85'));
    expect(price(const Money(100, 'JPY'), const Money(3462, 'EGP')), startsWith('1 EGP = 2.88'));
    expect(price(const Money(0, 'EGP'), const Money(10000, 'USD')), isNull);
  });
}

Account _account(String currency) => Account.fromJson(accountJson('a-$currency', currency, currency: currency));
