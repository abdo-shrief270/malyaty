import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  final save = find.byKey(const Key('category-save'));

  /// Answers the question in front with the button that says [label].
  Future<void> answer(WidgetTester tester, String label) async {
    await tester.tap(find.widgetWithText(AppButton, label).last);
    await tester.pumpAndSettle();
  }

  for (final language in ['ar', 'en']) {
    testWidgets('add: the main category brings its colour and group ($language)', (tester) async {
      final h = await openCategories(tester, language: language);
      await tapVisible(tester, find.byKey(const Key('categories-add')));
      await scrollTo(tester, find.byKey(const ValueKey('color-grey')));
      await tapVisible(tester, save);
      expect(find.text(t('validation.required', language: language)).hitTestable(), findsOneWidget);
      expect(h.api.sent('POST /categories'), isEmpty);

      await type(tester, 'category-name', '  شاي  ');
      await tapVisible(tester, find.byKey(const Key('category-parent_id')));
      expect(find.byKey(const ValueKey('choice-old')), findsNothing, reason: 'archived');
      expect(find.byKey(const ValueKey('choice-salary')), findsNothing, reason: 'income');
      await tester.tap(find.byKey(const ValueKey('choice-food')));
      await tester.pumpAndSettle();

      await tapVisible(tester, find.byKey(const Key('category-icon')));
      await type(tester, 'picker-search', language == 'ar' ? 'قهوه' : 'coff');
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('icon-house')), findsNothing);
      await tester.tap(find.byKey(const ValueKey('icon-coffee')));
      await tester.pumpAndSettle();

      final added = categoryJson('tea', 'شاي', parent: 'food');
      h.api
        ..json('POST /categories', {'data': added}, status: 201)
        ..json('GET /categories', {
          'data': [...categoriesJson()['data'] as List, added],
        });
      await tapVisible(tester, save);
      expect(h.api.lastBody('POST /categories'), {
        'name': 'شاي',
        'kind': 'expense',
        'parent_id': 'food',
        'icon': 'coffee',
        'color': '#C2410C',
        'budget_group': 'needs',
      });
      expect(find.text(t('categories.added', language: language, params: {'name': 'شاي'})), findsOneWidget);
      await tapVisible(tester, find.byKey(const ValueKey('category-open-food')));
      await scrollTo(tester, category('tea'));
    });
  }

  testWidgets('it is saved while the choice of an icon is open: the form closes with it', (tester) async {
    final h = await openCategories(tester);
    await tapVisible(tester, find.byKey(const Key('categories-add')));
    await type(tester, 'category-name', 'شاي');
    final late = Completer<http.Response>();
    h.api.on('POST /categories', (_) => late.future);
    await scrollTo(tester, save);
    await tester.tap(save);
    await tester.pump();
    await Scrollable.ensureVisible(tester.element(find.byKey(const Key('category-icon'))));
    await tester.pump();
    await tester.tap(find.byKey(const Key('category-icon')));
    await tester.pump(const Duration(seconds: 1));
    await tester.pump(const Duration(seconds: 1));
    expect(find.byKey(const ValueKey('icon-house')), findsOneWidget);
    late.complete(FakeApi.jsonResponse({'data': categoryJson('tea', 'شاي')}, 201));
    await tester.pumpAndSettle();
    expect(save, findsNothing, reason: 'a second Save would add it again');
    expect(category('home'), findsOneWidget);
  });

  testWidgets('add: income has no budget group, and the limit is explained', (tester) async {
    final h = await openCategories(tester);
    await tapVisible(tester, find.byKey(const Key('categories-add')));
    await type(tester, 'category-name', 'عمولات');
    await tapVisible(tester, find.byKey(const Key('category-budget_group')));
    await tester.tap(find.byKey(const ValueKey('choice-wants')));
    await tester.pumpAndSettle();
    await tapVisible(tester, find.byKey(const ValueKey('segment-income')).last);
    expect(find.byKey(const Key('category-budget_group')), findsNothing);
    h.api.fails('POST /categories', 409, 'category_limit_reached', details: {'limit': 500});
    await tapVisible(tester, save);
    expect(h.api.lastBody('POST /categories'), containsPair('kind', 'income'));
    expect(h.api.lastBody('POST /categories'), containsPair('budget_group', null));
    expect(find.text(t('categories.error.limit', params: {'limit': 500})).hitTestable(), findsOneWidget);
  });

  for (final (name, lost) in <(String, http.Response Function())>[
    ('no answer', () => throw http.ClientException('lost')),
    ('a 500', () => FakeApi.error(500, 'server_error', '')),
    ('an answer nobody can read', () => FakeApi.jsonResponse({'data': null}, 201)),
  ]) {
    testWidgets('add, then $name: it may be saved, and the list behind the form is fresh', (tester) async {
      final h = await openCategories(tester);
      await tapVisible(tester, find.byKey(const Key('categories-add')));
      await type(tester, 'category-name', 'شاي');
      h.api
        ..json('GET /categories', {
          'data': [...categoriesJson()['data'] as List, categoryJson('tea', 'شاي')],
        })
        ..on('POST /categories', (_) => lost());
      await tapVisible(tester, save);
      expect(find.text(t('categories.error.maybe_added')).hitTestable(), findsOneWidget);
      await goBack(tester);
      await scrollTo(tester, category('tea'));
    });
  }

  testWidgets('add inside: the main category is chosen already', (tester) async {
    await openCategories(tester);
    await tapVisible(tester, find.byKey(const ValueKey('category-open-food')));
    await tapVisible(tester, find.byKey(const ValueKey('category-add-in-food')));
    await scrollTo(tester, find.byKey(const Key('category-parent_id')));
    expect(
      find.descendant(of: find.byKey(const Key('category-parent_id')), matching: find.text('الطعام')),
      findsOneWidget,
    );
  });

  testWidgets('edit sends only what changed, and nothing when nothing did', (tester) async {
    final h = await openCategories(tester);
    await openInside(tester, 'food', 'groceries');
    await tapVisible(tester, save);
    expect(h.api.sent('PATCH /categories/groceries'), isEmpty);
    expect(find.text(t('categories.edit')), findsNothing);

    await tapVisible(tester, category('groceries'));
    await tapVisible(tester, find.byKey(const ValueKey('color-red')));
    h.api.json('PATCH /categories/groceries', {'data': categoryJson('groceries', 'بقالة', parent: 'food')});
    await tapVisible(tester, save);
    expect(h.api.lastBody('PATCH /categories/groceries'), {'color': '#B3261E'});
  });

  testWidgets('another kind lets go of the main category and the group; one in use is refused in words', (
    tester,
  ) async {
    final h = await openCategories(tester);
    await openInside(tester, 'food', 'cafes');
    await tapVisible(tester, find.byKey(const ValueKey('segment-income')).last);
    h.api.fails('PATCH /categories/cafes', 409, 'category_in_use');
    await tapVisible(tester, save);
    expect(h.api.lastBody('PATCH /categories/cafes'), {'kind': 'income', 'parent_id': null, 'budget_group': null});
    expect(find.text(t('categories.error.kind_in_use')).hitTestable(), findsOneWidget);
  });

  testWidgets('a message of the API stands at its field', (tester) async {
    final h = await openCategories(tester);
    await tapVisible(tester, category('home'));
    await type(tester, 'category-name', 'x');
    h.api.fails(
      'PATCH /categories/home',
      422,
      'validation_failed',
      details: {
        'fields': {
          'parent_id': ['Not this one.'],
        },
      },
    );
    await tapVisible(tester, save);
    await scrollTo(tester, find.text('Not this one.'));
    expect(find.byKey(const Key('form-error')), findsNothing);
  });

  testWidgets('a system category offers its name and looks only', (tester) async {
    await openCategories(tester);
    await tapVisible(tester, category('fees'));
    expect(find.text(t('categories.system_help')), findsOneWidget);
    await scrollTo(tester, find.byKey(const Key('category-icon')));
    await scrollTo(tester, find.byKey(const ValueKey('color-grey')));
    for (final key in ['parent_id', 'budget_group', 'archive', 'delete']) {
      expect(find.byKey(Key('category-$key')), findsNothing, reason: key);
    }
    expect(find.text(t('categories.kind')), findsNothing);
  });

  testWidgets('an icon the app does not know shows a neutral shape and is kept', (tester) async {
    final h = await openCategories(tester);
    await tapVisible(tester, find.byKey(const Key('categories-archive')));
    await tapVisible(tester, category('old'));
    await scrollTo(tester, find.text(t('categories.icon_unknown')));
    await scrollTo(tester, find.byKey(const Key('category-name')));
    await type(tester, 'category-name', 'سيارة');
    h.api.json('PATCH /categories/old', {'data': categoryJson('old', 'سيارة', archived: true)});
    await tapVisible(tester, save);
    expect(h.api.lastBody('PATCH /categories/old'), {'name': 'سيارة'});
  });

  testWidgets('nothing goes inside a category where money only changes hands', (tester) async {
    await openCategories(
      tester,
      prepare: (api) => api.json('GET /categories', {
        'data': [categoryJson('food', 'الطعام'), categoryJson('lent', 'سلف', system: 'loans_lent', counted: false)],
      }),
    );
    await tapVisible(tester, find.byKey(const Key('categories-add')));
    await tapVisible(tester, find.byKey(const Key('category-parent_id')));
    expect(find.byKey(const ValueKey('choice-food')), findsOneWidget);
    expect(find.byKey(const ValueKey('choice-lent')), findsNothing);
  });

  testWidgets('archiving a main category asks first and takes its children along', (tester) async {
    final h = await openCategories(tester);
    await tapVisible(tester, category('food'));
    expect(find.byKey(const Key('category-parent_id')), findsNothing, reason: 'it holds others');
    await tapVisible(tester, find.byKey(const Key('category-archive')));
    expect(find.text(t('categories.archive_children')), findsOneWidget);
    await answer(tester, t('common.cancel'));
    expect(h.api.sent('PATCH /categories/food'), isEmpty);

    h.api
      ..json('PATCH /categories/food', {'data': categoryJson('food', 'الطعام', archived: true)})
      ..json('GET /categories', {
        'data': [
          categoryJson('food', 'الطعام', archived: true),
          categoryJson('groceries', 'بقالة', parent: 'food', archived: true),
          categoryJson('home', 'البيت'),
        ],
      });
    await tapVisible(tester, find.byKey(const Key('category-archive')));
    await answer(tester, t('categories.archive'));
    expect(h.api.lastBody('PATCH /categories/food'), {'is_archived': true});
    await scrollTo(tester, find.text(t('categories.archived', params: {'count': 2})));
    expect(category('food'), findsNothing);
  });

  testWidgets('archiving saves what was changed in the form with it', (tester) async {
    final h = await openCategories(tester);
    await tapVisible(tester, category('home'));
    await type(tester, 'category-name', 'بيتنا');
    h.api.json('PATCH /categories/home', {'data': categoryJson('home', 'بيتنا', archived: true)});
    await tapVisible(tester, find.byKey(const Key('category-archive')));
    expect(h.api.lastBody('PATCH /categories/home'), {'name': 'بيتنا', 'is_archived': true});
    expect(find.text(t('categories.archived_done', params: {'name': 'بيتنا'})), findsOneWidget);
  });

  testWidgets('a child comes back only to a main category that is not archived', (tester) async {
    final h = await openCategories(tester);
    await tapVisible(tester, find.byKey(const Key('categories-archive')));
    await tapVisible(tester, category('parts'));
    h.api.fails('PATCH /categories/parts', 409, 'category_parent_archived');
    await tapVisible(tester, find.byKey(const Key('category-restore')));
    expect(h.api.lastBody('PATCH /categories/parts'), {'is_archived': false});
    expect(find.text(t('categories.error.parent_archived')).hitTestable(), findsOneWidget);

    await tapVisible(tester, find.byKey(const Key('category-parent_id')));
    await tester.tap(find.byKey(const ValueKey('choice-home')));
    await tester.pumpAndSettle();
    h.api.json('PATCH /categories/parts', {'data': categoryJson('parts', 'قطع غيار', parent: 'home')});
    await tapVisible(tester, find.byKey(const Key('category-restore')));
    expect(h.api.lastBody('PATCH /categories/parts'), {'parent_id': 'home', 'is_archived': false});
    expect(find.text(t('categories.restored', params: {'name': 'قطع غيار'})), findsOneWidget);
  });

  testWidgets('a category in use is not deleted but offered for the archive', (tester) async {
    final h = await openCategories(tester);
    await openInside(tester, 'food', 'groceries');
    h.api
      ..fails('DELETE /categories/groceries', 409, 'category_in_use')
      ..json('PATCH /categories/groceries', {'data': categoryJson('groceries', 'بقالة', archived: true)});
    await tapVisible(tester, find.byKey(const Key('category-delete')));
    await answer(tester, t('categories.delete'));
    expect(find.text(t('categories.in_use_archive')), findsOneWidget);
    await answer(tester, t('categories.archive'));
    expect(h.api.lastBody('PATCH /categories/groceries'), {'is_archived': true});
    expect(find.text(t('categories.archived_done', params: {'name': 'بقالة'})), findsOneWidget);
  });

  testWidgets('deleting: refused while others are inside, then done', (tester) async {
    final h = await openCategories(tester);
    await tapVisible(tester, category('food'));
    h.api.fails('DELETE /categories/food', 409, 'category_has_children');
    await tapVisible(tester, find.byKey(const Key('category-delete')));
    await answer(tester, t('categories.delete'));
    expect(find.text(t('categories.error.has_children')).hitTestable(), findsOneWidget);

    h.api
      ..noContent('DELETE /categories/food')
      ..json('GET /categories', {
        'data': [categoryJson('home', 'البيت')],
      });
    await tapVisible(tester, find.byKey(const Key('category-delete')));
    await answer(tester, t('categories.delete'));
    expect(find.text(t('categories.deleted', params: {'name': 'الطعام'})), findsOneWidget);
    expect(category('food'), findsNothing);
    expect(category('home'), findsOneWidget);
  });
}
