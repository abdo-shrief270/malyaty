import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/people_ledger/people_ledger_feature.dart';
import 'package:malyaty/features/shared_expenses/shared_expenses_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// Every screen of both features on a small phone with large letters, in both languages: nothing overflows, and every
/// control can be hit.
void main() {
  Future<void> allOf(WidgetTester tester) async {
    await expectLater(tester, meetsGuideline(iOSTapTargetGuideline));
    await expectLater(tester, meetsGuideline(labeledTapTargetGuideline));
    final list = find.byType(ListView).hitTestable();
    for (var i = 0; i < 12 && list.evaluate().isNotEmpty; i++) {
      await tester.drag(list.last, const Offset(0, -300), warnIfMissed: false);
      await tester.pumpAndSettle();
      await expectLater(tester, meetsGuideline(iOSTapTargetGuideline));
    }
    expect(tester.takeException(), isNull);
  }

  for (final language in ['ar', 'en']) {
    PeopleHarness app() => PeopleHarness(language: language)..members = 2;

    group(language, () {
      for (final (name, open) in <(String, Future<Object?> Function(BuildContext))>[
        ('people', openPeople),
        ('lending', lendMoney),
        ('a late loan', (context) => openLoan(context, 'l1')),
        ('a loan that is partly paid', (context) => openLoan(context, 'l2')),
        ('shared costs', openSplits),
        ('splitting', splitCost),
        ('a shared cost', (context) => openSplit(context, 's1')),
        ('one that is paid back', (context) => openSplit(context, 's2')),
      ]) {
        testWidgets(name, (tester) async {
          await app().start(tester, open);
          await allOf(tester);
        });
      }

      testWidgets('what goes wrong in the form of a loan', (tester) async {
        final it = app();
        it.api.fails('POST /loans', 500, 'server_error');
        await it.start(tester, (context) => lendMoney(context));
        await tapKey(tester, 'loan-save');
        await allOf(tester);
        await fill(tester, 'loan-amount', '123456789.5');
        await tapKey(tester, 'loan-person');
        await tester.tap(find.text(names['omar']!).last);
        await tester.pumpAndSettle();
        await tapKey(tester, 'loan-save');
        await allOf(tester);
        await scrollTo(tester, byKey('unsure-again'));
      });

      for (final method in ['exact', 'percent']) {
        testWidgets('splitting by $method, and what goes wrong', (tester) async {
          final it = app();
          it.api.fails('POST /shared-expenses', 500, 'server_error');
          await it.start(tester, splitCost);
          await tapKey(tester, 'split-save');
          await allOf(tester);
          await fill(tester, 'split-title', 'عشاء');
          await fill(tester, 'split-amount', '123456789.5');
          for (final who in ['mona', 'nour']) {
            await tapKey(tester, 'add-person');
            await tester.tap(find.text(names[who]!).last);
            await tester.pumpAndSettle();
          }
          await tapKey(tester, 'method-$method');
          await allOf(tester);
          await tapKey(tester, 'split-save');
          await scrollTo(tester, byKey('unsure-again'));
          await allOf(tester);
        });
      }

      testWidgets('taking a split away', (tester) async {
        await app().start(tester, (context) => openSplit(context, 's1'));
        await tapKey(tester, 'split-remove');
        await expectLater(tester, meetsGuideline(iOSTapTargetGuideline));
        await scrollTo(tester, byKey('remove-both'));
        await scrollTo(tester, byKey('remove-confirm'));
        expect(tester.takeException(), isNull);
      });
    });
  }
}
