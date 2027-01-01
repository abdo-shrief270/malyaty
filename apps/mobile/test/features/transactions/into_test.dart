import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/money/money.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/harness.dart' show tapVisible;
import 'support.dart';

const _send = 'POST /transactions/transfer';

void main() {
  Future<EntriesHarness> open(WidgetTester tester, {String currency = 'EGP', bool hidden = false}) async {
    final h = EntriesHarness();
    if (hidden) h.hideBalances();
    if (currency != 'EGP') {
      h.places = [
        for (final place in h.places)
          place['id'] == 'visa' ? accountJson('visa', 'بطاقة', type: 'credit_card', currency: currency) : place,
      ];
    }
    await h.start(
      tester,
      (context) => moveMoneyInto(
        context,
        'visa',
        amount: Money(345000, currency),
        title: 'سدد البطاقة',
        about: 'عليك سداد المبلغ',
      ),
    );
    return h;
  }

  testWidgets('money goes into the account it is for, with the amount filled in', (tester) async {
    final h = await open(tester);
    expect(find.text('سدد البطاقة'), findsOneWidget);
    expect(find.text('عليك سداد المبلغ'), findsOneWidget);
    // It is a transfer and stays one.
    expect(byKey('type-expense'), findsNothing);
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody(_send), {
      'from_account_id': 'cash',
      'to_account_id': 'visa',
      'amount': money(345000),
      'status': 'posted',
    });
  });

  testWidgets('from another currency it is what arrives, and what leaves is asked for', (tester) async {
    final h = await open(tester, currency: 'KWD');
    await tapKey(tester, 'entry-save');
    expect(h.api.sent(_send), isEmpty);
    await fill(tester, 'entry-amount', '50');
    await tapKey(tester, 'entry-save');
    final body = h.api.lastBody(_send);
    expect(body['received'], money(345000, 'KWD'));
    expect(body['amount'], money(5000));
  });

  testWidgets('nothing is lost by leaving what nobody touched, and a hidden amount stays hidden', (tester) async {
    await open(tester, hidden: true);
    expect(byKey('entry-amount-hidden'), findsOneWidget);
    await tapVisible(tester, find.byType(BackButton));
    expect(find.text('سدد البطاقة'), findsNothing);
  });
}
