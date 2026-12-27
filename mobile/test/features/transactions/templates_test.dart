import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/transactions/presentation/templates_screen.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart' show SizedBox;

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  const use = 'POST /templates/rent/use';

  Future<EntriesHarness> open(
    WidgetTester tester,
    List<Map<String, dynamic>> templates, {
    String language = 'ar',
    List<String> permissions = allRights,
    void Function(EntriesHarness h)? prepare,
  }) async {
    final h = EntriesHarness(language: language, permissions: permissions)..templates = templates;
    for (final template in templates) {
      h.knowsTemplate(template['id'] as String);
    }
    prepare?.call(h);
    await h.start(tester, openTemplates);
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('favourites come first, and one tap records ($language)', (tester) async {
      final h = await open(tester, [
        templateJson('ride', 'مواصلات'),
        templateJson('rent', 'الإيجار', favorite: true, shared: true),
      ], language: language);
      expect(tester.getTopLeft(find.text('الإيجار')).dy, lessThan(tester.getTopLeft(find.text('مواصلات')).dy));
      expect(inside('template-rent', t('templates.for_all', language: language)), findsOneWidget);
      expect(inside('template-ride', t('accounts.private_choice', language: language)), findsOneWidget);
      await tapKey(tester, 'use-rent');
      expect(h.made, 1);
      expect(h.api.lastBody(use), isEmpty);
      expect(find.text(t('templates.used', language: language, params: {'name': 'الإيجار'})), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a double tap records once', (tester) async {
    final answer = Completer<void>();
    late final EntriesHarness h;
    h = await open(tester, [templateJson('rent', 'الإيجار')]);
    h.api.on(use, (request) async {
      await answer.future;
      return h.record(request);
    });
    await scrollTo(tester, byKey('use-rent'));
    final place = tester.getCenter(byKey('use-rent'));
    await tester.tapAt(place);
    await tester.tapAt(place);
    await tester.pump();
    await tester.tapAt(place);
    answer.complete();
    await tester.pump();
    await tester.tapAt(place);
    await tester.pumpAndSettle();
    expect(h.api.sent(use), hasLength(1));
    expect(h.made, 1);
  });

  testWidgets('a lost answer keeps the key, so a second tap does not record it twice', (tester) async {
    final h = await open(tester, [templateJson('rent', 'الإيجار')]);
    h.api.on(use, (request) {
      h.record(request);
      throw http.ClientException('lost');
    });
    await tapKey(tester, 'use-rent');
    expect(find.text(t('transactions.error.maybe_added')), findsOneWidget);
    h.knowsTemplate('rent');
    await tapKey(tester, 'use-rent');
    expect(h.api.sent(use), hasLength(2));
    expect(h.made, 1);
  });

  testWidgets('one without an amount asks for it first', (tester) async {
    final h = await open(tester, [
      templateJson('rent', 'الإيجار', payload: {'type': 'expense', 'account_id': 'cash'}),
    ]);
    await tapKey(tester, 'use-rent');
    await tapKey(tester, 'use-confirm');
    expect(find.text(t('validation.required')), findsOneWidget);
    expect(h.api.sent(use), isEmpty);
    await fill(tester, 'use-amount', '3000');
    await tapKey(tester, 'use-confirm');
    expect(h.api.lastBody(use), {'amount': money(300000)});
    expect(h.made, 1);
  });

  testWidgets('a transfer between two currencies asks for both amounts', (tester) async {
    final h = await open(tester, [
      templateJson(
        'rent',
        'توفير',
        payload: {'type': 'transfer', 'from_account_id': 'salary', 'to_account_id': 'dollars', 'amount': money(542300)},
      ),
    ]);
    await tapKey(tester, 'use-rent');
    await fill(tester, 'use-received', '100');
    expect(inside('unit-price', '54.23'), findsOneWidget);
    await tapKey(tester, 'use-confirm');
    expect(h.api.lastBody(use), {'amount': money(542300), 'received': money(10000, 'USD')});
  });

  testWidgets('one whose account is gone is looked at in the form', (tester) async {
    final h = await open(tester, [
      templateJson(
        'rent',
        'الإيجار',
        payload: {
          'type': 'expense',
          'amount': money(300000),
          'description': 'إيجار الشقة',
          'contact_id': 'mona',
          'tag_ids': ['t2'],
        },
      ),
    ]);
    await tapKey(tester, 'use-rent');
    expect(h.api.sent(use), isEmpty);
    await scrollTo(tester, find.text('إيجار الشقة'));
    await scrollTo(tester, find.text('منى السيد'));
    await scrollTo(tester, find.text('الساحل'));
    await tapKey(tester, 'entry-account');
    await tapText(tester, 'حساب الراتب');
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody('POST /transactions'), containsPair('account_id', 'salary'));
    expect(h.api.lastBody('POST /transactions'), containsPair('amount', money(300000)));
    // Both screens are done.
    expect(byKey('use-rent'), findsNothing);
  });

  testWidgets('a new one is made by hand, without an amount', (tester) async {
    final h = await open(tester, []);
    expect(find.text(t('templates.empty')), findsOneWidget);
    h.api.on('POST /templates', (request) {
      final made = {...templateJson('new', 'مواصلات'), ...h.api.lastBody('POST /templates')};
      h.templates = [made];
      return FakeApi.jsonResponse({'data': made}, 201);
    });
    await tapKey(tester, 'templates-add');
    await tapKey(tester, 'entry-save');
    expect(find.text(t('validation.required')), findsOneWidget);
    await fill(tester, 'template-name', 'مواصلات');
    await tapKey(tester, 'entry-account');
    await tapText(tester, 'نقدية البيت');
    await tapKey(tester, 'template-shared');
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody('POST /templates'), {
      'name': 'مواصلات',
      'is_shared': true,
      'is_favorite': false,
      'payload': {'type': 'expense', 'account_id': 'cash'},
    });
    expect(byKey('template-new'), findsOneWidget);
  });

  testWidgets('one is made from a transaction, without its day', (tester) async {
    final h = EntriesHarness();
    h.api.json('POST /templates', {'data': templateJson('new', 'غداء')}, status: 201);
    await h.start(tester, (context) => openTransaction(context, 'e1'));
    await tapKey(tester, 'entry-template');
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody('POST /templates'), {
      'name': 'غداء مع الفريق',
      'is_shared': false,
      'is_favorite': false,
      'payload': {
        'type': 'expense',
        'account_id': 'cash',
        'amount': money(12050),
        'description': 'غداء مع الفريق',
        'lines': [
          {'category_id': 'food'},
        ],
      },
    });
  });

  testWidgets('a change sends only what is different', (tester) async {
    final h = await open(tester, [templateJson('rent', 'الإيجار')]);
    await tapKey(tester, 'more-rent');
    await tapKey(tester, 'template-favor');
    expect(h.api.lastBody('PATCH /templates/rent'), {'is_favorite': true});
    await waitForMessage(tester);
    await tapKey(tester, 'more-rent');
    await tapKey(tester, 'template-edit');
    await fill(tester, 'template-name', 'إيجار البيت');
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody('PATCH /templates/rent'), {'name': 'إيجار البيت'});
    expect(inside('template-rent', 'إيجار البيت'), findsOneWidget);
    await waitForMessage(tester);
    await tapKey(tester, 'more-rent');
    await tapKey(tester, 'template-edit');
    await fill(tester, 'entry-amount', '60');
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody('PATCH /templates/rent'), {
      'payload': {'type': 'expense', 'account_id': 'cash', 'amount': money(6000)},
    });
  });

  testWidgets('deleting asks first', (tester) async {
    final h = await open(tester, [templateJson('rent', 'الإيجار')]);
    await tapKey(tester, 'more-rent');
    await tapKey(tester, 'template-delete');
    expect(h.api.sent('DELETE /templates/rent'), isEmpty);
    await tapText(tester, t('templates.delete'));
    expect(h.api.sent('DELETE /templates/rent'), hasLength(1));
    expect(byKey('template-rent'), findsNothing);
  });

  testWidgets('one of somebody else can be used, not changed; a viewer uses none', (tester) async {
    await open(tester, [templateJson('rent', 'الإيجار', shared: true, can: false)]);
    expect(byKey('use-rent'), findsOneWidget);
    expect(byKey('more-rent'), findsNothing);
    await tester.pumpWidget(const SizedBox());
    await open(tester, [templateJson('rent', 'الإيجار', shared: true, can: false)], permissions: viewerRights);
    expect(byKey('template-rent'), findsOneWidget);
    expect(byKey('use-rent'), findsNothing);
    expect(byKey('templates-add'), findsNothing);
  });

  testWidgets('a template fills the form, after a question when something was typed', (tester) async {
    final h = EntriesHarness()
      ..templates = [
        templateJson('rent', 'الإيجار', payload: {'type': 'income', 'account_id': 'salary', 'amount': money(300000)}),
      ];
    await h.start(tester, addTransaction);
    await fill(tester, 'entry-amount', '7');
    await tapKey(tester, 'entry-more');
    await tapKey(tester, 'entry-template');
    await tapKey(tester, 'pick-template-rent');
    await tapText(tester, t('templates.fill_yes'));
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody('POST /transactions'), {
      'type': 'income',
      'account_id': 'salary',
      'amount': money(300000),
      'status': 'posted',
    });
  });
}
