import 'dart:async';

import 'package:flutter/semantics.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/categories/presentation/categories_providers.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  for (final language in ['ar', 'en']) {
    String s(String key, [Map<String, Object?> params = const {}]) => t(key, language: language, params: params);

    testWidgets('closed main categories, what is inside, income, the archive and the search ($language)', (
      tester,
    ) async {
      await openCategories(tester, language: language);
      expect(find.text(['بقالة', 'مقاهٍ'].join(s('common.list_separator'))), findsOneWidget, reason: 'named, closed');
      expect(category('groceries'), findsNothing);
      await tester.tap(find.byTooltip(s('categories.expand', {'name': 'الطعام'})));
      await tester.pumpAndSettle();
      await scrollTo(tester, category('groceries'));
      expect(category('sweets'), findsNothing, reason: 'archived');
      expect(find.text('الراتب'), findsNothing);
      await scrollTo(tester, find.text(s('categories.used_by_app')));

      await tapVisible(tester, find.byKey(const Key('categories-archive')));
      expect(find.text(s('categories.archived', {'count': 3})), findsOneWidget);
      await scrollTo(tester, category('sweets'));
      expect(find.text(s('categories.inside_of', {'name': 'الطعام'})), findsOneWidget);

      // ة and ه, and vowel marks, make no difference; a child brings its parent.
      await search(tester, 'categories-search', 'بقاله');
      await scrollTo(tester, category('groceries'));
      expect(category('food'), findsOneWidget);
      expect(category('home'), findsNothing);
      await search(tester, 'categories-search', 'zzz');
      expect(find.text(s('common.no_match')), findsOneWidget);

      await tapVisible(tester, find.byKey(const ValueKey('segment-income')));
      expect(category('salary'), findsOneWidget, reason: 'the search starts again');
      expect(category('food'), findsNothing);
    });
  }

  testWidgets('the row on More needs the permission to see categories', (tester) async {
    final h = categoriesHarness(permissions: const []);
    await h.pump(tester);
    await tester.tap(moreTab);
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('more-categories')), findsNothing);
  });

  testWidgets('a viewer reads: no control, and a row only opens what is inside', (tester) async {
    await openCategories(tester, permissions: const ['categories.view']);
    expect(find.text(t('categories.read_only')), findsOneWidget);
    expect(find.byKey(const Key('categories-add')), findsNothing);
    expect(find.byKey(const Key('categories-reorder')), findsNothing);
    await tapVisible(tester, category('food'));
    await scrollTo(tester, category('groceries'));
    expect(find.byKey(const ValueKey('category-add-in-food')), findsNothing);
    await tester.tap(category('groceries'));
    await tester.pumpAndSettle();
    expect(find.text(t('categories.edit')), findsNothing);
  });

  testWidgets('a screen reader hears whether a main category is open', (tester) async {
    final semantics = tester.ensureSemantics();
    await openCategories(tester);
    final button = find.byKey(const ValueKey('category-open-food'));
    Matcher says(String key, {required bool expanded}) => isSemantics(
      tooltip: t(key, params: {'name': 'الطعام'}),
      isButton: true,
      hasTapAction: true,
      hasExpandedState: true,
      isExpanded: expanded,
    );
    expect(tester.getSemantics(button), says('categories.expand', expanded: false));
    await tester.tap(button);
    await tester.pumpAndSettle();
    expect(tester.getSemantics(button), says('categories.collapse', expanded: true));
    semantics.dispose();
  });

  testWidgets('a member who does not manage changes only what `can` allows', (tester) async {
    await openCategories(
      tester,
      permissions: const ['categories.view', 'categories.create', 'categories.update', 'categories.delete'],
      prepare: (api) => api.json('GET /categories', {
        'data': [categoryJson('food', 'الطعام', can: false), categoryJson('mine', 'هوايتي')],
      }),
    );
    expect(find.text(t('categories.own_only')), findsOneWidget);
    expect(find.byKey(const Key('categories-add')), findsOneWidget);
    expect(find.byKey(const Key('categories-reorder')), findsNothing, reason: 'the order needs `manage`');
    await tapVisible(tester, category('food'));
    expect(find.text(t('categories.edit')), findsNothing);
    await tapVisible(tester, category('mine'));
    expect(find.text(t('categories.edit')), findsOneWidget);
  });

  for (final code in ['module_disabled', 'forbidden']) {
    testWidgets('403 $code: a sentence and nothing to press', (tester) async {
      await openCategories(tester, prepare: (api) => api.fails('GET /categories', 403, code, message: ''));
      expect(find.text(t('error.$code')), findsOneWidget);
      expect(find.byKey(const Key('categories-add')), findsNothing);
      expect(find.text(t('common.try_again')), findsNothing);
    });
  }

  testWidgets('loading, an error with a way to try again, and empty', (tester) async {
    final answer = Completer<http.Response>();
    final h = categoriesHarness()..api.on('GET /categories', (_) => answer.future);
    await h.pump(tester);
    await tester.tap(moreTab);
    await tester.pumpAndSettle();
    await tapVisible(tester, find.byKey(const Key('more-categories')));
    expect(find.bySemanticsLabel(t('common.loading')), findsOneWidget);

    answer.complete(FakeApi.error(500, 'server_error', ''));
    await tester.pumpAndSettle();
    expect(find.text(t('error.generic')), findsOneWidget);

    h.api.json('GET /categories', {'data': <Object>[]});
    await tapVisible(tester, find.text(t('common.try_again')));
    expect(find.text(t('categories.empty')), findsOneWidget);
  });

  testWidgets('without a connection the last answer is shown with a notice, and a write says why it failed', (
    tester,
  ) async {
    final h = await openCategories(tester);
    await goBack(tester);
    h.api.offline = true;
    await tapVisible(tester, find.byKey(const Key('more-categories')));
    expect(find.text(t('home.offline')), findsOneWidget);
    await tapVisible(tester, category('home'));
    await type(tester, 'category-name', 'بيتنا');
    await tapVisible(tester, find.byKey(const Key('category-save')));
    expect(find.text(t('error.network')), findsOneWidget);
  });

  testWidgets('what the API refused does not come back while it is out of reach, nor from the phone', (tester) async {
    final h = await openCategories(tester);
    expect(category('home'), findsOneWidget);
    expect(h.prefs.values['cache.categories.01WSHOME'], contains('home'));

    h.api.fails('GET /categories', 403, 'forbidden', message: '');
    h.container.invalidate(categoriesLoaderProvider);
    await tester.pumpAndSettle();
    expect(find.text(t('error.forbidden')), findsOneWidget);
    expect(h.prefs.values['cache.categories.01WSHOME'], isNot(contains('home')));

    final late = Completer<http.Response>();
    h.api.on('GET /categories', (_) => late.future);
    h.container.invalidate(categoriesLoaderProvider);
    await tester.pump();
    expect(category('home'), findsNothing, reason: 'also while it loads again');
    late.completeError(http.ClientException('lost'));
    await tester.pumpAndSettle();
    expect(category('home'), findsNothing);
    expect(find.text(t('error.forbidden')), findsOneWidget);
  });

  testWidgets('what was saved stays when the list cannot load again after it', (tester) async {
    final h = await openCategories(tester);
    await tapVisible(tester, category('home'));
    await type(tester, 'category-name', 'بيتنا');
    h.api
      ..json('PATCH /categories/home', {'data': categoryJson('home', 'بيتنا')})
      ..fails('GET /categories', 500, 'server_error');
    await tapVisible(tester, find.byKey(const Key('category-save')));
    await scrollTo(tester, find.text(t('home.offline')));
    await scrollTo(tester, find.text('بيتنا'));
    expect(find.text('البيت'), findsNothing);
  });

  testWidgets('what somebody else added is there the next time the screen opens', (tester) async {
    final h = await openCategories(tester);
    await goBack(tester);
    h.api.json('GET /categories', {
      'data': [categoryJson('new', 'جديد')],
    });
    await tapVisible(tester, find.byKey(const Key('more-categories')));
    expect(category('new'), findsOneWidget);
    expect(category('food'), findsNothing);
  });

  testWidgets('another workspace never sees the categories of the last one', (tester) async {
    final h = categoriesHarness();
    final second = Completer<http.Response>();
    h.api
      ..json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'Shop')],
      })
      ..on(
        'GET /categories',
        (r) => r.headers['X-Workspace-Id'] == '01WSSHOP' ? second.future : FakeApi.jsonResponse(categoriesJson()),
      );
    await h.pump(tester);
    final seen = h.container.listen(categoriesProvider, (_, _) {});
    await tester.pumpAndSettle();
    expect(seen.read().value!.find('food')?.name, 'الطعام');

    h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP');
    await tester.pumpAndSettle();
    expect(seen.read().isLoading, isTrue);
    expect(seen.read().hasValue, isFalse);
    second.complete(
      FakeApi.jsonResponse({
        'data': [categoryJson('stock', 'بضاعة')],
      }),
    );
    await tester.pumpAndSettle();
    expect(seen.read().value!.all.single.id, 'stock');
    expect(h.prefs.values.keys, containsAll(['cache.categories.01WSHOME', 'cache.categories.01WSSHOP']));
  });

  group('order', () {
    testWidgets('dragged by the handle, saved with the archived ones at the end', (tester) async {
      final h = await openCategories(tester, small: false);
      h.api.json('POST /categories/reorder', {'data': <Object>[]});
      await tester.tap(find.byKey(const Key('categories-reorder')));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('category-order-old')), findsNothing);

      await tester.tap(find.byKey(const Key('category-order-save')));
      await tester.pumpAndSettle();
      expect(h.api.sent('POST /categories/reorder'), isEmpty, reason: 'nothing moved');

      final handle = await tester.startGesture(tester.getCenter(find.byKey(const ValueKey('category-handle-fees'))));
      await tester.pump(const Duration(milliseconds: 100));
      for (var i = 0; i < 10; i++) {
        await handle.moveBy(const Offset(0, -30));
        await tester.pump(const Duration(milliseconds: 50));
      }
      await handle.up();
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('category-order-save')));
      await tester.pumpAndSettle();
      expect(h.api.lastBody('POST /categories/reorder'), {
        'ids': ['fees', 'food', 'home', 'old'],
      });
      expect(find.text(t('categories.reorder_saved')), findsOneWidget);
    });

    testWidgets('a screen reader moves a row with its actions, also inside a main category', (tester) async {
      final semantics = tester.ensureSemantics();
      final h = await openCategories(tester);
      await tester.tap(find.byKey(const Key('categories-reorder')));
      await tester.pumpAndSettle();
      await tapVisible(tester, find.byKey(const ValueKey('category-order-food')));
      expect(find.text(t('categories.reorder_inside', params: {'name': 'الطعام'})), findsOneWidget);

      final words = WidgetsLocalizations.of(tester.element(find.byKey(const Key('category-order-save'))));
      tester.semantics.customAction(
        find.semantics.byLabel(RegExp('مقاهٍ')).first,
        CustomSemanticsAction(label: words.reorderItemUp),
      );
      await tester.pumpAndSettle();
      h.api.fails('POST /categories/reorder', 422, 'validation_failed', message: 'The list is not complete.');
      await tester.tap(find.byKey(const Key('category-order-save')));
      await tester.pumpAndSettle();
      expect(h.api.lastBody('POST /categories/reorder'), {
        'ids': ['cafes', 'groceries', 'sweets'],
      });
      expect(find.text(t('categories.reorder_changed')), findsOneWidget);
      semantics.dispose();
    });

    testWidgets('after a refusal what was added in the meantime stands at the end of my order', (tester) async {
      final h = await openCategories(tester, small: false);
      await tester.tap(find.byKey(const Key('categories-reorder')));
      await tester.pumpAndSettle();
      final semantics = tester.ensureSemantics();
      await tester.pumpAndSettle();
      final words = WidgetsLocalizations.of(tester.element(find.byKey(const Key('category-order-save'))));
      tester.semantics.customAction(
        find.semantics.byLabel(RegExp('البيت')).first,
        CustomSemanticsAction(label: words.reorderItemToStart),
      );
      await tester.pumpAndSettle();
      h.api
        ..fails('POST /categories/reorder', 422, 'validation_failed')
        ..json('GET /categories', {
          'data': [...categoriesJson()['data'] as List, categoryJson('new', 'جديد')],
        });
      await tester.tap(find.byKey(const Key('category-order-save')));
      await tester.pumpAndSettle();
      h.api.json('POST /categories/reorder', {'data': <Object>[]});
      await tester.tap(find.byKey(const Key('category-order-save')));
      await tester.pumpAndSettle();
      expect(h.api.lastBody('POST /categories/reorder'), {
        'ids': ['home', 'food', 'fees', 'new', 'old'],
      });
      semantics.dispose();
    });
  });
}
