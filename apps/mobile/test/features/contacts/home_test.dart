import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/privacy/balance_visibility.dart';
import 'package:malyaty/features/contacts/domain/contact.dart';
import 'package:malyaty/features/contacts/presentation/dues_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

const route = 'GET /dashboard';

Map<String, dynamic> openDuesJson({
  int remaining = 0,
  int late = 0,
  int lateCount = 0,
  bool converted = false,
  List<String> unconverted = const [],
}) => {
  'remaining': money(remaining),
  'late': money(late),
  'late_count': lateCount,
  'is_converted': converted,
  'unconverted_currencies': unconverted,
};

void main() {
  Finder tile(String direction) => find.byKey(ValueKey('dues_$direction'));
  Finder inside(String direction, String words) =>
      find.descendant(of: tile(direction), matching: find.textContaining(words));

  ContactsHarness harness({
    String language = 'ar',
    String persona = 'freelancer',
    List<String> permissions = allRights,
    Map<String, dynamic>? receivable,
    Map<String, dynamic>? payable,
  }) {
    final h = ContactsHarness(language: language, persona: persona, permissions: permissions)
      ..widgets = ['dues_receivable', 'dues_payable']
      ..quickActions = ['dues.receivable'];
    h.api.json(route, {
      'widgets': [
        {'key': 'dues_receivable', 'size': 'sm', 'data': receivable ?? openDuesJson(remaining: 650000)},
        {'key': 'dues_payable', 'size': 'sm', 'data': payable ?? openDuesJson(remaining: 1200000)},
      ],
    });
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('what is owed each way, how much is late, and what has no rate ($language)', (tester) async {
      final h = harness(
        language: language,
        receivable: openDuesJson(remaining: 650000, late: 500000, lateCount: 1, converted: true),
        payable: openDuesJson(lateCount: 2, unconverted: ['USD']),
      );
      await h.pump(tester, small: true);
      expect(h.api.sent(route).single.url.queryParameters, {'keys': 'dues_receivable,dues_payable'});
      await scrollTo(tester, tile('payable'));
      expect(inside('receivable', '6,500'), findsOneWidget);
      expect(inside('receivable', '5,000'), findsOneWidget);
      expect(inside('receivable', '≈'), findsOneWidget);
      expect(
        find.text(t('dues.tile.no_total', language: language, params: {'currencies': 'USD'})),
        findsOneWidget,
        reason: 'no 0 where nobody knows',
      );
      expect(find.text(t('dues.tile.late_count', language: language, params: {'count': 2})), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('each opens its own side', (tester) async {
    final h = harness();
    await h.pump(tester);
    await tapVisible(tester, tile('payable'));
    expect(h.api.sent('GET /dues').last.url.queryParameters, containsPair('filter[direction]', 'payable'));
    await goBack(tester);
    await tapVisible(tester, tile('receivable'));
    expect(h.api.sent('GET /dues').last.url.queryParameters, containsPair('filter[direction]', 'receivable'));
  });

  testWidgets('hidden balances: neither what is owed nor how much of it is late', (tester) async {
    final h = harness(receivable: openDuesJson(remaining: 650000, late: 500000, lateCount: 1));
    await h.pump(tester);
    h.container.read(balanceHiddenProvider.notifier).toggle();
    await tester.pumpAndSettle();
    expect(inside('receivable', '6,500'), findsNothing);
    expect(inside('receivable', '5,000'), findsNothing);
  });

  testWidgets('a failure says so, a tap tries again, and later the last answer stays without a connection', (
    tester,
  ) async {
    final h = harness();
    h.api.fails(route, 500, 'server_error');
    await h.pump(tester);
    expect(inside('receivable', t('dues.tile.failed')), findsOneWidget);
    h.api.json(route, {
      'widgets': [
        {'key': 'dues_receivable', 'data': openDuesJson(remaining: 650000)},
        {'key': 'dues_payable', 'data': null},
      ],
    });
    await tapVisible(tester, tile('receivable'));
    expect(find.byType(DuesScreen), findsNothing);
    expect(inside('receivable', '6,500'), findsOneWidget);
    expect(inside('payable', t('dues.tile.failed')), findsOneWidget);
    h.api.fails(route, 500, 'server_error');
    await tapVisible(tester, tile('payable'));
    expect(inside('receivable', '6,500'), findsOneWidget);
  });

  testWidgets('"owed to you" records an amount, and the home page follows', (tester) async {
    final h = harness();
    h.api.on('POST /dues', (_) => FakeApi.jsonResponse({'data': dueJson('new', amount: 100000)}, 201));
    await h.pump(tester);
    await tapVisible(tester, find.text(t('dues.quick_receivable')));
    await tapVisible(tester, find.byKey(const Key('due-contact')));
    await tester.tap(find.byKey(const Key('contact-picker-add')));
    await tester.pumpAndSettle();
    // Who pays a freelancer is a client.
    expect(tester.widgetList<Checkbox>(find.byType(Checkbox)).map((box) => box.value), [true, false, false, false]);
    await goBack(tester);
    await tester.tap(find.byKey(const ValueKey('pick-contact-mona')));
    await tester.pumpAndSettle();
    await type(tester, 'due-title', 'Logo');
    await type(tester, 'due-amount', '1000');
    await tester.pumpAndSettle();
    final asked = h.api.sent(route).length;
    await tapVisible(tester, find.byKey(const Key('due-save')));
    expect(h.api.lastBody('POST /dues'), containsPair('direction', 'receivable'));
    expect(find.text(t('dues.added')), findsOneWidget);
    expect(h.api.sent(route).length, greaterThan(asked));
  });

  testWidgets('without the right to see the contacts it says why nothing opens', (tester) async {
    final h = harness(permissions: [...dueRights, 'tenancy.view']);
    await h.pump(tester);
    await tapVisible(tester, find.text(t('dues.quick_receivable')));
    expect(find.text(t('dues.needs_contacts')), findsOneWidget);
  });

  test('what a new contact most likely is', () {
    expect(usualRole('essentials'), ContactRole.person);
    expect(usualRole('essentials', moneyIn: true), ContactRole.person);
    expect(usualRole('freelancer', moneyIn: true), ContactRole.client);
    expect(usualRole('freelancer'), isNull);
    expect(usualRole('business', moneyIn: true), isNull);
    expect(usualRole(null), isNull);
  });
}
