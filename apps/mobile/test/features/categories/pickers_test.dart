import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/categories/categories_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  /// Starts the app and opens a picker over it, as a form of another feature will. [result] is what it returned.
  Future<(Harness, T? Function())> open<T>(
    WidgetTester tester,
    Future<T?> Function(BuildContext context) pick, {
    String language = 'ar',
    List<String> permissions = allCategoryRights,
    void Function(FakeApi api)? prepare,
  }) async {
    final h = categoriesHarness(language: language, permissions: permissions);
    prepare?.call(h.api);
    await h.pump(tester, small: true);
    T? result;
    pick(tester.element(moreTab)).then((value) => result = value);
    await tester.pumpAndSettle();
    return (h, () => result);
  }

  Finder row(String id) => find.byKey(ValueKey('pick-$id'));

  group('category', () {
    for (final language in ['ar', 'en']) {
      testWidgets('children under parents, of one kind, with the archived current value ($language)', (tester) async {
        final (_, result) = await open<CategoryPick>(
          tester,
          (context) => pickCategory(context, kind: CategoryKind.expense, currentId: 'parts'),
          language: language,
        );
        expect(row('food'), findsOneWidget);
        expect(row('none'), findsNothing);
        expect(row('sweets'), findsNothing, reason: 'archived');
        expect(row('salary'), findsNothing, reason: 'income');
        await scrollTo(tester, row('parts'));
        expect(find.text(t('categories.in_archive', language: language)), findsOneWidget);
        expect(
          find.text(t('categories.inside_of', language: language, params: {'name': 'سيارة قديمة'})),
          findsOneWidget,
        );
        expect(row('old'), findsNothing);

        await search(tester, 'picker-search', 'مقاه');
        await tapVisible(tester, row('cafes'));
        expect(result()?.category?.name, 'مقاهٍ');
      });
    }

    testWidgets('where money only changes hands is no choice, unless it is the current value', (tester) async {
      Future<void> check({String? current}) async {
        await open<CategoryPick>(
          tester,
          (context) => pickCategory(context, kind: CategoryKind.expense, currentId: current),
          prepare: (api) => api.json('GET /categories', {
            'data': [categoryJson('food', 'الطعام'), categoryJson('lent', 'سلف', system: 'loans_lent', counted: false)],
          }),
        );
        expect(row('food'), findsOneWidget);
        expect(row('lent'), current == null ? findsNothing : findsOneWidget);
      }

      await check();
      await tester.pumpWidget(const SizedBox());
      await check(current: 'lent');
    });

    testWidgets('none, when it is offered', (tester) async {
      final (_, result) = await open<CategoryPick>(
        tester,
        (context) => pickCategory(context, kind: CategoryKind.expense, allowNone: true),
      );
      await tapVisible(tester, row('none'));
      expect(result(), isNotNull);
      expect(result()!.category, isNull);
    });

    testWidgets('a new one is made from what was typed and picked at once', (tester) async {
      final (h, result) = await open<CategoryPick>(
        tester,
        (context) => pickCategory(context, kind: CategoryKind.expense),
      );
      await search(tester, 'picker-search', 'شاي');
      expect(find.text(t('common.no_match')), findsOneWidget);
      await tester.tap(find.byKey(const Key('category-picker-add')));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('segment-income')), findsNothing, reason: 'an expense is wanted');
      h.api.json('POST /categories', {'data': categoryJson('tea', 'شاي')}, status: 201);
      await tapVisible(tester, find.byKey(const Key('category-save')));
      expect(h.api.lastBody('POST /categories'), containsPair('name', 'شاي'));
      expect(result()?.category?.id, 'tea');
      expect(find.byKey(const Key('picker-search')), findsNothing);
    });

    testWidgets('no "add" without the right to', (tester) async {
      await open<CategoryPick>(
        tester,
        (context) => pickCategory(context, kind: CategoryKind.expense),
        permissions: const ['categories.view'],
      );
      expect(row('food'), findsOneWidget);
      expect(find.byKey(const Key('category-picker-add')), findsNothing);
    });

    testWidgets('a refusal is shown in words', (tester) async {
      await open<CategoryPick>(
        tester,
        (context) => pickCategory(context, kind: CategoryKind.expense),
        prepare: (api) => api.fails('GET /categories', 403, 'forbidden', message: ''),
      );
      expect(find.text(t('error.forbidden')), findsOneWidget);
      expect(find.byKey(const Key('category-picker-add')), findsNothing);
    });
  });

  group('tags', () {
    Finder tag(String id) => find.byKey(ValueKey('pick-tag-$id'));

    for (final language in ['ar', 'en']) {
      testWidgets('many values, a search, and a new one on the fly ($language)', (tester) async {
        final (h, result) = await open<List<TagSummary>>(
          tester,
          (context) => pickTags(
            context,
            selected: const [TagSummary(id: 't7', name: 'رمضان')],
          ),
          language: language,
          prepare: (api) => api.on('GET /tags', (r) {
            final name = r.url.queryParameters['filter[name]'];
            return FakeApi.jsonResponse(
              tagsJson([
                if (name == null || name.startsWith('المدرس')) tagJson('t1', 'المدرسة'),
                if (name == null) ...[tagJson('t2', 'الساحل'), tagJson('t7', 'رمضان')],
              ]),
            );
          }),
        );
        expect(tag('t7'), findsOneWidget, reason: 'first, and once');
        await tapVisible(tester, tag('t2'));
        await tapVisible(tester, tag('t7'));

        await search(tester, 'picker-search', 'المدرسه');
        expect(tag('t1'), findsOneWidget);
        expect(find.byKey(const Key('tag-picker-create')), findsNothing, reason: 'it is the same name');

        await search(tester, 'picker-search', 'سفر');
        h.api.fails(
          'POST /tags',
          422,
          'validation_failed',
          details: {
            'fields': {
              'name': ['There is one already.'],
            },
          },
        );
        await tapVisible(tester, find.byKey(const Key('tag-picker-create')));
        expect(find.text('There is one already.'), findsOneWidget);
        h.api.json('POST /tags', {'data': tagJson('t8', 'سفر')}, status: 201);
        await tapVisible(tester, find.byKey(const Key('tag-picker-create')));
        await scrollTo(tester, tag('t8'));

        await tester.tap(find.byKey(const Key('tag-picker-done')));
        await tester.pumpAndSettle();
        expect(result()?.map((tag) => tag.id), ['t2', 't8']);
      });
    }

    testWidgets('another workspace never sees the tags of the last one, also when its own do not load', (tester) async {
      final (h, _) = await open<List<TagSummary>>(
        tester,
        (context) => pickTags(context),
        prepare: (api) => api
          ..json('GET /me/workspaces', {
            'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'Shop')],
          })
          ..on(
            'GET /tags',
            (r) => r.headers['X-Workspace-Id'] == '01WSSHOP'
                ? FakeApi.error(500, 'server_error', '')
                : FakeApi.jsonResponse(tagsJson([tagJson('t1', 'المدرسة')])),
          ),
      );
      expect(tag('t1'), findsOneWidget);
      h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP');
      await tester.pumpAndSettle();
      expect(find.text(t('error.generic')), findsOneWidget);
      expect(tag('t1'), findsNothing);
    });

    testWidgets('without the right to add nothing is offered; closing changes nothing', (tester) async {
      final (_, result) = await open<List<TagSummary>>(
        tester,
        (context) => pickTags(context),
        permissions: const ['categories.view'],
        prepare: (api) => api.on(
          'GET /tags',
          (r) => FakeApi.jsonResponse(
            tagsJson([if (r.url.queryParameters['filter[name]'] == null) tagJson('t1', 'المدرسة')]),
          ),
        ),
      );
      await tapVisible(tester, tag('t1'));
      await search(tester, 'picker-search', 'سفر');
      expect(find.byKey(const Key('tag-picker-create')), findsNothing);
      expect(find.text(t('common.no_match')), findsOneWidget);
      await tester.tapAt(const Offset(10, 5));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('picker-search')), findsNothing);
      expect(result(), isNull);
    });
  });
}
