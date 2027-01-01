import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/holdings/domain/holding.dart';
import 'package:malyaty/features/holdings/presentation/holding_form_screen.dart';

import '../goals/support.dart' show chooseDay;
import 'support.dart';

const route = 'POST /holdings';

/// The form for something that is owned.
void main() {
  Future<OwnedHarness> openNew(WidgetTester tester, {String language = 'ar', int members = 1}) async {
    final h = OwnedHarness(language: language, members: members);
    await h.start(tester, addHolding);
    return h;
  }

  Future<OwnedHarness> change(WidgetTester tester, String id, {void Function(OwnedHarness h)? prepare}) async {
    final h = OwnedHarness();
    prepare?.call(h);
    await h.start(tester, (context) => changeHolding(context, Holding.fromJson(h.holdingOf(id)!)));
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('gold: what it is worth follows what is typed ($language)', (tester) async {
      final h = await openNew(tester, language: language);
      await fill(tester, 'holding-name', 'خاتم');
      expect(inside('worth-today', h.s('worth.form.type_weight')), findsOneWidget);
      await fill(tester, 'holding-grams', '12.5');
      await scrollTo(tester, byKey('worth-today'));
      expect(inside('worth-today', '77,500'), findsOneWidget);
      await tapKey(tester, 'karat-24');
      await scrollTo(tester, byKey('worth-today'));
      expect(inside('worth-today', '88,500'), findsOneWidget);
      await tapKey(tester, 'holding-save');
      expect(h.api.lastBody(route), {
        'type': 'gold',
        'name': 'خاتم',
        'grams': '12.5',
        'karat': 24,
        'visibility': 'workspace',
      });
      expect(find.text(h.s('worth.form.added')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a certificate: what it pays is worked out, and its payouts are planned', (tester) async {
    final h = await openNew(tester);
    await tapKey(tester, 'group-savings');
    await fill(tester, 'holding-name', 'شهادة');
    await fill(tester, 'holding-paid', '150000');
    await fill(tester, 'holding-rate', '18');
    await tapKey(tester, 'holding-frequency');
    await tapKey(tester, 'frequency-monthly');
    await scrollTo(tester, byKey('worth-pays'));
    expect(inside('worth-pays', '2,250'), findsOneWidget);
    await tapKey(tester, 'holding-account');
    await tapText(tester, 'حساب الراتب');
    await tapKey(tester, 'holding-save');
    expect(h.api.lastBody(route), {
      'type': 'certificate',
      'name': 'شهادة',
      'purchase_amount': money(15000000),
      'return_rate': '18',
      'payout_frequency': 'monthly',
      'payout_account_id': 'salary',
      'visibility': 'workspace',
      'plan_payouts': true,
    });
  });

  testWidgets('what pays once at the end needs its last day', (tester) async {
    final h = await openNew(tester);
    await tapKey(tester, 'group-savings');
    await fill(tester, 'holding-name', 'وديعة');
    await fill(tester, 'holding-paid', '1000');
    await tapKey(tester, 'holding-frequency');
    await tapKey(tester, 'frequency-at_end');
    await tapKey(tester, 'holding-save');
    expect(find.text(t('worth.form.missing_end')), findsOneWidget);
    await tapKey(tester, 'holding-matures_on');
    await chooseDay(tester, '31');
    expect(find.text(t('worth.form.missing_end')), findsNothing, reason: 'what is put right is red no more');
    await tapKey(tester, 'holding-save');
    expect(h.api.lastBody(route)['matures_on'], '2026-12-31');
  });

  testWidgets('what is missing is said at its field, and nothing is sent', (tester) async {
    final h = await openNew(tester);
    await tapKey(tester, 'holding-save');
    expect(find.text(t('worth.form.missing_name')), findsOneWidget);
    expect(find.text(t('worth.form.missing_grams')), findsOneWidget);
    await tapKey(tester, 'group-vehicle');
    await tapKey(tester, 'holding-save');
    expect(find.text(t('worth.form.missing_worth')), findsOneWidget);
    expect(h.api.sent(route), isEmpty);
  });

  testWidgets('another currency reads the amounts again, also the one that is folded away', (tester) async {
    final h = await openNew(tester);
    await tapKey(tester, 'group-vehicle');
    await fill(tester, 'holding-name', 'سيارة');
    await fill(tester, 'holding-worth-typed', '12');
    await tapText(tester, t('transactions.more'));
    await fill(tester, 'holding-paid', '15');
    await tapText(tester, t('transactions.less'));
    await tapVisible(tester, find.byTooltip(t('amount.change_currency')));
    await tapText(tester, 'KWD');
    await tapKey(tester, 'holding-save');
    expect(h.api.lastBody(route)['worth'], money(12000, 'KWD'));
    expect(h.api.lastBody(route)['purchase_amount'], money(15000, 'KWD'));
  });

  testWidgets('another kind counts in its own currency, and nothing typed for the one before stands in the way', (
    tester,
  ) async {
    final h = await openNew(tester);
    await tapKey(tester, 'group-savings');
    await fill(tester, 'holding-name', 'ذهب');
    await tapVisible(tester, find.byTooltip(t('amount.change_currency')));
    await tapText(tester, 'KWD');
    await fill(tester, 'holding-paid', '1000');
    await tapKey(tester, 'group-gold');
    await fill(tester, 'holding-grams', '10');
    await tapKey(tester, 'holding-save');
    expect(h.api.lastBody(route).containsKey('purchase_amount'), isFalse);
  });

  testWidgets('what could not be read in a field that is gone does not stand in the way', (tester) async {
    final h = await openNew(tester);
    await tapKey(tester, 'group-savings');
    await fill(tester, 'holding-name', 'ذهب');
    await fill(tester, 'holding-paid', '10.555');
    await tapKey(tester, 'group-gold');
    await fill(tester, 'holding-grams', '10');
    await tapKey(tester, 'holding-save');
    expect(h.api.sent(route), hasLength(1));
  });

  testWidgets('whether only I see it is asked where there is somebody else', (tester) async {
    await openNew(tester);
    await tapText(tester, t('transactions.more'));
    expect(byKey('holding-private'), findsNothing);
  });

  testWidgets('something private pays into a private account', (tester) async {
    final h = await openNew(tester, members: 2);
    await tapKey(tester, 'group-savings');
    await fill(tester, 'holding-name', 'شهادة');
    await fill(tester, 'holding-paid', '1000');
    await tapText(tester, t('transactions.more'));
    await tapKey(tester, 'holding-private');
    await tapKey(tester, 'holding-frequency');
    await tapKey(tester, 'frequency-monthly');
    await tapKey(tester, 'holding-account');
    await tapText(tester, 'حساب الراتب');
    expect(find.text(t('worth.form.account_shared')), findsOneWidget);
    await tapKey(tester, 'holding-account');
    await tapText(tester, 'محفظة الهاتف');
    expect(find.text(t('worth.form.account_shared')), findsNothing);
    await tapKey(tester, 'holding-save');
    expect(h.api.lastBody(route)['visibility'], 'private');
  });

  testWidgets('a lost answer: saving again as it is adds one thing, and the warning stays until it is known', (
    tester,
  ) async {
    final h = await openNew(tester);
    await fill(tester, 'holding-name', 'خاتم');
    await fill(tester, 'holding-grams', '5');
    h.api.on(route, (request) {
      h.create(request);
      return FakeApi.error(504, 'server_error', 'No.');
    });
    await tapKey(tester, 'holding-save');
    expect(find.text(t('worth.unsure.lost')), findsOneWidget);
    h.api.fails(route, 429, 'rate_limited');
    await tapKey(tester, 'holding-save');
    expect(find.text(t('worth.unsure.lost')), findsOneWidget);
    h.api.on(route, h.create);
    await tapKey(tester, 'holding-save');
    expect(h.addedOnce, 1);
    expect(h.keysOf(route).toSet(), hasLength(1));
  });

  testWidgets('a request that is stuck is sent as a new one only on purpose', (tester) async {
    final h = await openNew(tester);
    await fill(tester, 'holding-name', 'خاتم');
    await fill(tester, 'holding-grams', '5');
    h.api.fails(route, 500, 'server_error');
    await tapKey(tester, 'holding-save');
    expect(find.text(t('worth.unsure.stuck')), findsOneWidget);
    h.api.on(route, h.create);
    await tapKey(tester, 'unsure-again');
    expect(h.keysOf(route).toSet(), hasLength(2));
  });

  testWidgets('only what changed is sent, and nothing when nothing did', (tester) async {
    final h = await change(tester, 'cert');
    await tapKey(tester, 'holding-save');
    expect(h.api.sent('PATCH /holdings/cert'), isEmpty);
  });

  testWidgets('a change of one field sends that field', (tester) async {
    final h = await change(tester, 'cert');
    await fill(tester, 'holding-name', 'شهادة البنك');
    await tapKey(tester, 'holding-save');
    expect(h.api.lastBody('PATCH /holdings/cert'), {'name': 'شهادة البنك'});
  });

  testWidgets('hidden amounts stay hidden until somebody wants to change them', (tester) async {
    await change(tester, 'cert', prepare: (h) => h.hideBalances());
    expect(find.textContaining('150,000', findRichText: true), findsNothing);
    await tapKey(tester, 'holding-paid-hidden');
    expect(fieldValue(tester, 'holding-paid').text, contains('150,000'));
  });

  testWidgets('a lost answer to a change says so until it is saved', (tester) async {
    final h = await change(tester, 'car');
    h.api.fails('PATCH /holdings/car', 502, 'server_error');
    await fill(tester, 'holding-name', 'عربيتي');
    await tapKey(tester, 'holding-save');
    expect(find.text(t('worth.form.unsure_change')), findsOneWidget);
    await fill(tester, 'holding-name', 'عربيتنا');
    expect(find.text(t('worth.form.unsure_change')), findsOneWidget);
    h.knowsHolding('car');
    await tapKey(tester, 'holding-save');
    expect(byKey('holding-name'), findsNothing);
  });

  testWidgets('what the API refuses in a folded field is unfolded', (tester) async {
    final h = await openNew(tester);
    await fill(tester, 'holding-name', 'خاتم');
    await fill(tester, 'holding-grams', '5');
    h.api.fails(
      route,
      422,
      'validation_failed',
      details: {
        'fields': {
          'purchased_on': ['That day is still to come.'],
        },
      },
    );
    await tapKey(tester, 'holding-save');
    await scrollTo(tester, find.text('That day is still to come.'));
    expect(find.text('That day is still to come.'), findsOneWidget);
    h.api.fails(route, 409, 'holdings_limit_reached');
    await tapKey(tester, 'holding-save');
    expect(find.text(t('worth.error.limit')), findsOneWidget);
  });

  testWidgets('what is typed is not lost without a question, and a late answer says nothing in another workspace', (
    tester,
  ) async {
    final h = await openNew(tester);
    await fill(tester, 'holding-name', 'خاتم');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.stay'));
    await fill(tester, 'holding-grams', '5');
    final answer = Completer<http.Response>();
    h.api.on(route, (_) => answer.future);
    await tester.tap(byKey('holding-save'));
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    answer.complete(FakeApi.jsonResponse({'data': holdingJson('made', 'gold', 'خاتم')}, 201));
    await tester.pumpAndSettle();
    expect(find.text(t('worth.form.added')), findsNothing);
    expect(byKey('holding-name'), findsNothing);
  });
}
