import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/transactions/domain/entry_draft.dart';
import 'package:malyaty/features/transactions/presentation/entry_form_screen.dart' show changeTransaction;
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/harness.dart';
import 'support.dart';

/// Projects, as they hand themselves in.
class _Projects implements EntryProjects {
  static const names = {'site': 'تجديد الموقع', 'logo': 'شعار النور'};

  String picks = 'site';
  final marked = <String?>[];
  final opened = <String>[];

  @override
  Future<Named?> pick(BuildContext context, {String? currentId}) async {
    marked.add(currentId);
    return (id: picks, name: names[picks]!);
  }

  @override
  void open(BuildContext context, String id) => opened.add(id);

  @override
  String? nameOf(WidgetRef ref, String id) => names[id] ?? '';
}

/// The project an expense or an income is for: `transaction.project` of the capabilities.
void main() {
  const create = 'POST /transactions';
  const rights = [...allRights, 'projects.view'];
  const on = {'transaction.project'};
  late _Projects projects;

  setUp(() => projects = _Projects());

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
    h.container.read(entryProjectsDoorProvider.notifier).use(projects);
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
    testWidgets('an expense is recorded for a project, and it can be taken off again ($language)', (tester) async {
      final h = await open(tester, (context, _) => addTransaction(context), language: language);
      await fill(tester, 'entry-amount', '20');
      await tapKey(tester, 'entry-more');
      expect(inside('entry-project', t('transactions.project_none', language: language)), findsOneWidget);
      await tapKey(tester, 'entry-project');
      expect(inside('entry-project', 'تجديد الموقع'), findsOneWidget);
      await tapVisible(tester, find.byTooltip(t('transactions.filter.clear_one', language: language)));
      expect(inside('entry-project', 'تجديد الموقع'), findsNothing);
      await tapKey(tester, 'entry-project');
      await tapKey(tester, 'entry-save');
      expect(h.api.lastBody(create)['lines'], [
        {'category_id': null, 'project_id': 'site'},
      ]);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('nothing is said about a project nobody touched', (tester) async {
    final h = await open(tester, (context, _) => addTransaction(context));
    await fill(tester, 'entry-amount', '20');
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody(create), isNot(contains('lines')));
  });

  testWidgets('opened for a project it is chosen already, and each new part is for it', (tester) async {
    final h = await open(tester, (context, _) => addTransaction(context, project: 'site'));
    expect(inside('entry-project', 'تجديد الموقع'), findsOneWidget);
    await fill(tester, 'entry-amount', '20');
    await tapKey(tester, 'entry-split');
    await fill(tester, 'part-amount-0', '5');
    await fill(tester, 'part-amount-1', '15');
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody(create)['lines'], [
      {'category_id': null, 'amount': money(500), 'project_id': 'site'},
      {'category_id': null, 'amount': money(1500), 'project_id': 'site'},
    ]);
  });

  testWidgets('a transfer and a template are for no project', (tester) async {
    await open(tester, (context, _) => addTransaction(context, project: 'site'));
    await tapKey(tester, 'type-transfer');
    expect(byKey('entry-project'), findsNothing);
    final draft = EntryDraft.of(
      Transaction.fromJson(
        entryJson(
          'a',
          lines: [lineJson('l', 12050, category: food, project: 'site')],
        ),
      ),
    );
    expect(draft.template()['lines'], [
      {'category_id': 'food'},
    ]);
    final bare = EntryDraft.of(Transaction.fromJson(entryJson('a', lines: [lineJson('l', 12050, project: 'site')])));
    expect(bare.template(), isNot(contains('lines')));
  });

  for (final (name, permissions, fields) in [
    ('the field is off', rights, <String>{}),
    ('projects may not be seen', allRights, on),
  ]) {
    testWidgets('where $name no project is asked for', (tester) async {
      await open(
        tester,
        (context, _) => addTransaction(context, project: 'site'),
        permissions: permissions,
        fields: fields,
      );
      await tapKey(tester, 'entry-more');
      expect(byKey('entry-project'), findsNothing);
    });

    testWidgets('where $name a record keeps the project it has', (tester) async {
      final h = await change(
        tester,
        [lineJson('l1', 12050, category: food, project: 'site')],
        permissions: permissions,
        fields: fields,
      );
      await scrollTo(tester, byKey('entry-project'));
      expect(tester.widget<PickRow>(byKey('entry-project')).onPick, isNull);
      await fill(tester, 'entry-description', 'عشاء');
      await tapKey(tester, 'entry-save');
      expect(h.api.lastBody('PATCH /transactions/e1'), {'description': 'عشاء'});
    });
  }

  testWidgets('parts for different projects keep theirs until one is chosen for all', (tester) async {
    final h = await change(tester, [
      lineJson('l1', 7000, category: food, project: 'site'),
      lineJson('l2', 5050, category: home),
    ]);
    await scrollTo(tester, byKey('entry-project'));
    expect(inside('entry-project', t('transactions.projects_mixed')), findsOneWidget);
    projects.picks = 'logo';
    await tapKey(tester, 'entry-project');
    expect(projects.marked, [null]);
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody('PATCH /transactions/e1'), {
      'lines': [
        {'id': 'l1', 'category_id': 'food', 'amount': money(7000), 'project_id': 'logo'},
        {'id': 'l2', 'category_id': 'home', 'amount': money(5050), 'project_id': 'logo'},
      ],
    });
  });

  testWidgets('what the API says about the project stands at it', (tester) async {
    final h = await open(tester, (context, _) => addTransaction(context));
    h.api.fails(
      create,
      422,
      'validation_failed',
      details: {
        'fields': {
          'lines.0.project_id': ['This project is not here any more.'],
        },
      },
    );
    await fill(tester, 'entry-amount', '20');
    await tapKey(tester, 'entry-save');
    await scrollTo(tester, byKey('entry-project'));
    expect(inside('entry-project', 'This project is not here any more.'), findsOneWidget);
  });

  testWidgets('its page names the project and leads to it', (tester) async {
    await open(
      tester,
      (context, _) => openTransaction(context, 'e1'),
      prepare: (h) => h.change('e1', {
        'lines': [lineJson('l1', 7000, project: 'site'), lineJson('l2', 5050, project: 'gone')],
      }),
    );
    await scrollTo(tester, byKey('entry-project-gone'));
    expect(inside('entry-project-gone', t('transactions.no_name')), findsOneWidget);
    await tapKey(tester, 'entry-project-site');
    expect(projects.opened, ['site']);
  });

  testWidgets('without the right its page says nothing of the project', (tester) async {
    await open(
      tester,
      (context, _) => openTransaction(context, 'e1'),
      permissions: allRights,
      prepare: (h) => h.change('e1', {
        'lines': [lineJson('l1', 12050, project: 'site')],
      }),
    );
    expect(byKey('entry-project-site'), findsNothing);
  });

  testWidgets('the list is narrowed to a project, which no transfer has', (tester) async {
    final h = await open(tester, (context, _) => openTransactions(context));
    Map<String, String> asked() => h.api.sent('GET /transactions').last.url.queryParameters;
    await tapKey(tester, 'transactions-filter');
    await tapKey(tester, 'filter-project');
    await tapKey(tester, 'filter-apply');
    expect(asked()['filter[project_id]'], 'site');
    expect(inside('filter-words', 'تجديد الموقع'), findsOneWidget);
    await tapKey(tester, 'only-transfer');
    expect(asked(), isNot(contains('filter[project_id]')));
    await tapKey(tester, 'transactions-filter');
    expect(byKey('filter-project'), findsNothing);
  });

  test('a list for a project shows what has a part for it', () {
    const query = TransactionQuery(project: (id: 'site', name: ''));
    Transaction entry(String? project) => Transaction.fromJson(
      entryJson(
        'a',
        lines: [
          lineJson('l', 1),
          lineJson('m', 2, project: project),
        ],
      ),
    );
    expect(query.matches(entry('site')), isTrue);
    expect(query.matches(entry(null)), isFalse);
    expect(query.isOfOneWorkspace, isTrue);
  });
}
