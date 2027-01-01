import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/transactions/domain/entry_draft.dart';
import 'package:malyaty/features/transactions/presentation/entry_form_screen.dart' show changeTransaction;
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/harness.dart';
import 'support.dart';

/// Cars and other things, as they hand themselves in.
class _CostCenters implements EntryProjects {
  static const names = {'car': 'إلنترا', 'flat': 'شقة مدينة نصر'};

  String picks = 'car';
  final opened = <String>[];

  @override
  Future<Named?> pick(BuildContext context, {String? currentId}) async => (id: picks, name: names[picks]!);

  @override
  void open(BuildContext context, String id) => opened.add(id);

  @override
  String? nameOf(WidgetRef ref, String id) => names[id] ?? '';
}

/// What an expense is a cost of: `transaction.cost_center` of the capabilities. It works as the project does, see
/// `project_test.dart`, but only an expense asks for it.
void main() {
  const create = 'POST /transactions';
  const rights = [...allRights, 'cost_centers.view'];
  const on = {'transaction.cost_center'};
  late _CostCenters things;

  setUp(() => things = _CostCenters());

  Future<EntriesHarness> open<T>(
    WidgetTester tester,
    Future<T> Function(BuildContext context, EntriesHarness h) screen, {
    String language = 'ar',
    List<String> permissions = rights,
    Set<String> fields = on,
    void Function(EntriesHarness h)? prepare,
  }) async {
    final h = EntriesHarness(language: language, permissions: permissions, fields: fields);
    prepare?.call(h);
    await h.pump(tester, small: true);
    h.container.read(entryCostCentersDoorProvider.notifier).use(things);
    screen(tester.element(find.byType(Scaffold).first), h).ignore();
    await tester.pumpAndSettle();
    return h;
  }

  Future<EntriesHarness> change(
    WidgetTester tester,
    List<Map<String, dynamic>> lines, {
    List<String> permissions = rights,
    Set<String> fields = on,
  }) => open(
    tester,
    (context, h) => changeTransaction(context, Transaction.fromJson(h.entryOf('e1')!)),
    permissions: permissions,
    fields: fields,
    prepare: (h) => h.change('e1', {'lines': lines}),
  );

  for (final language in ['ar', 'en']) {
    testWidgets('an expense is recorded for the car, and it can be taken off again ($language)', (tester) async {
      final h = await open(tester, (context, _) => addTransaction(context), language: language);
      await fill(tester, 'entry-amount', '20');
      await tapKey(tester, 'entry-more');
      expect(inside('entry-cost-center', t('transactions.cost_center_none', language: language)), findsOneWidget);
      await tapKey(tester, 'entry-cost-center');
      expect(inside('entry-cost-center', 'إلنترا'), findsOneWidget);
      await tapVisible(tester, find.byTooltip(t('transactions.filter.clear_one', language: language)));
      expect(inside('entry-cost-center', 'إلنترا'), findsNothing);
      await tapKey(tester, 'entry-cost-center');
      await tapKey(tester, 'entry-save');
      expect(h.api.lastBody(create)['lines'], [
        {'category_id': null, 'cost_center_id': 'car'},
      ]);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('opened for the car it is chosen already, and each new part is for it', (tester) async {
    final h = await open(tester, (context, _) => addTransaction(context, costCenter: 'car'));
    expect(inside('entry-cost-center', 'إلنترا'), findsOneWidget);
    await fill(tester, 'entry-amount', '20');
    await tapKey(tester, 'entry-split');
    await fill(tester, 'part-amount-0', '5');
    await fill(tester, 'part-amount-1', '15');
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody(create)['lines'], [
      {'category_id': null, 'amount': money(500), 'cost_center_id': 'car'},
      {'category_id': null, 'amount': money(1500), 'cost_center_id': 'car'},
    ]);
  });

  testWidgets('an income and a transfer ask for none', (tester) async {
    await open(tester, (context, _) => addTransaction(context));
    await tapKey(tester, 'entry-more');
    expect(byKey('entry-cost-center'), findsOneWidget);
    await tapKey(tester, 'type-income');
    expect(byKey('entry-cost-center'), findsNothing);
    await tapKey(tester, 'type-transfer');
    expect(byKey('entry-cost-center'), findsNothing);
  });

  test('a template is for nothing', () {
    final draft = EntryDraft.of(
      Transaction.fromJson(
        entryJson(
          'a',
          lines: [lineJson('l', 12050, category: food, costCenter: 'car')],
        ),
      ),
    );
    expect(draft.template()['lines'], [
      {'category_id': 'food'},
    ]);
  });

  for (final (name, permissions, fields) in [
    ('the field is off', rights, <String>{}),
    ('the car may not be seen', allRights, on),
  ]) {
    testWidgets('where $name nothing is asked for, and a record keeps what it has', (tester) async {
      final h = await change(
        tester,
        [lineJson('l1', 12050, category: food, costCenter: 'car')],
        permissions: permissions,
        fields: fields,
      );
      await scrollTo(tester, byKey('entry-cost-center'));
      expect(tester.widget<PickRow>(byKey('entry-cost-center')).onPick, isNull);
      await fill(tester, 'entry-description', 'بنزين');
      await tapKey(tester, 'entry-save');
      expect(h.api.lastBody('PATCH /transactions/e1'), {'description': 'بنزين'});
    });
  }

  testWidgets('parts for different things keep theirs until one is chosen for all', (tester) async {
    final h = await change(tester, [
      lineJson('l1', 7000, category: food, costCenter: 'car'),
      lineJson('l2', 5050, category: home),
    ]);
    await scrollTo(tester, byKey('entry-cost-center'));
    expect(inside('entry-cost-center', t('transactions.cost_centers_mixed')), findsOneWidget);
    things.picks = 'flat';
    await tapKey(tester, 'entry-cost-center');
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody('PATCH /transactions/e1'), {
      'lines': [
        {'id': 'l1', 'category_id': 'food', 'amount': money(7000), 'cost_center_id': 'flat'},
        {'id': 'l2', 'category_id': 'home', 'amount': money(5050), 'cost_center_id': 'flat'},
      ],
    });
  });

  testWidgets('what the API says about it stands at it', (tester) async {
    final h = await open(tester, (context, _) => addTransaction(context));
    h.api.fails(
      create,
      422,
      'validation_failed',
      details: {
        'fields': {
          'lines.0.cost_center_id': ['This is archived.'],
        },
      },
    );
    await fill(tester, 'entry-amount', '20');
    await tapKey(tester, 'entry-save');
    await scrollTo(tester, byKey('entry-cost-center'));
    expect(inside('entry-cost-center', 'This is archived.'), findsOneWidget);
  });

  testWidgets('its page names the car and leads to it', (tester) async {
    await open(
      tester,
      (context, _) => openTransaction(context, 'e1'),
      prepare: (h) => h.change('e1', {
        'lines': [lineJson('l1', 7000, costCenter: 'car'), lineJson('l2', 5050, costCenter: 'gone')],
      }),
    );
    await scrollTo(tester, byKey('entry-cost-center-gone'));
    expect(inside('entry-cost-center-gone', t('transactions.no_name')), findsOneWidget);
    await tapKey(tester, 'entry-cost-center-car');
    expect(things.opened, ['car']);
  });

  testWidgets('the list is narrowed to the car, which no transfer is for', (tester) async {
    final h = await open(tester, (context, _) => openTransactions(context));
    Map<String, String> asked() => h.api.sent('GET /transactions').last.url.queryParameters;
    await tapKey(tester, 'transactions-filter');
    await tapKey(tester, 'filter-cost-center');
    await tapKey(tester, 'filter-apply');
    expect(asked()['filter[cost_center_id]'], 'car');
    expect(inside('filter-words', 'إلنترا'), findsOneWidget);
    await tapKey(tester, 'only-transfer');
    expect(asked(), isNot(contains('filter[cost_center_id]')));
  });

  test('a list for the car shows what has a part for it', () {
    const query = TransactionQuery(costCenter: (id: 'car', name: ''));
    Transaction entry(String? id) => Transaction.fromJson(
      entryJson(
        'a',
        lines: [
          lineJson('l', 1),
          lineJson('m', 2, costCenter: id),
        ],
      ),
    );
    expect(query.matches(entry('car')), isTrue);
    expect(query.matches(entry(null)), isFalse);
    expect(query.isOfOneWorkspace, isTrue);
  });
}
