import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/categories/presentation/categories_providers.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  Future<Harness> openTags(
    WidgetTester tester, {
    String language = 'ar',
    List<String> permissions = allCategoryRights,
    void Function(FakeApi api)? prepare,
  }) async {
    final h = await openCategories(tester, language: language, permissions: permissions, prepare: prepare);
    await tapVisible(tester, find.byKey(const ValueKey('segment-tags')));
    return h;
  }

  Finder tag(String id) => find.byKey(ValueKey('tag-$id'));

  for (final language in ['ar', 'en']) {
    testWidgets('pages, search, and the same pages again after a change ($language)', (tester) async {
      final h = await openTags(
        tester,
        language: language,
        prepare: (api) => api.on('GET /tags', (r) {
          final query = r.url.queryParameters;
          if (query['filter[name]'] == 'عيد') return FakeApi.jsonResponse(tagsJson([tagJson('t9', 'عيد الفطر')]));
          if (query['filter[name]'] != null) return FakeApi.jsonResponse(tagsJson([]));
          return FakeApi.jsonResponse(
            query['cursor'] == null
                ? tagsJson([tagJson('t1', 'المدرسة')], next: 'c2')
                : tagsJson([tagJson('t2', 'الساحل')]),
          );
        }),
      );
      expect(tag('t2'), findsNothing);
      await tapVisible(tester, find.byKey(const Key('tags-more')));
      await scrollTo(tester, tag('t2'));
      expect(find.byKey(const Key('tags-more')), findsNothing);

      h.api.json('PATCH /tags/t2', {'data': tagJson('t2', 'الشمال')});
      await tapVisible(tester, tag('t2'));
      await type(tester, 'tag-name', 'الشمال');
      await tapVisible(tester, find.byKey(const Key('tag-save')));
      expect(h.api.lastBody('PATCH /tags/t2'), {'name': 'الشمال'});
      await scrollTo(tester, tag('t2'));

      await search(tester, 'categories-search', 'عيد');
      expect(tag('t9'), findsOneWidget);
      expect(tag('t1'), findsNothing);
      await search(tester, 'categories-search', 'لا شيء');
      expect(find.text(t('common.no_match', language: language)), findsOneWidget);
    });
  }

  testWidgets('a next page that fails says so and can be asked for again', (tester) async {
    final h = await openTags(
      tester,
      prepare: (api) => api.json('GET /tags', tagsJson([tagJson('t1', 'المدرسة')], next: 'c2')),
    );
    h.api.fails('GET /tags', 500, 'server_error', message: '');
    await tapVisible(tester, find.byKey(const Key('tags-more')));
    await scrollTo(tester, find.text(t('error.generic')));
    expect(tag('t1'), findsOneWidget);
    h.api.json('GET /tags', tagsJson([tagJson('t2', 'الساحل')]));
    await tapVisible(tester, find.byKey(const Key('tags-more')));
    await scrollTo(tester, tag('t2'));
  });

  testWidgets('add: a name that exists is refused at the field, then a new one appears', (tester) async {
    final h = await openTags(tester, prepare: (api) => api.json('GET /tags', tagsJson([])));
    expect(find.text(t('tags.empty')), findsOneWidget);
    await tapVisible(tester, find.byKey(const Key('categories-add')));
    await tapVisible(tester, find.byKey(const Key('tag-save')));
    expect(find.text(t('validation.required')), findsOneWidget);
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
    await type(tester, 'tag-name', 'المدرسة');
    await tapVisible(tester, find.byKey(const Key('tag-save')));
    expect(find.text('There is one already.'), findsOneWidget);

    h.api
      ..json('POST /tags', {'data': tagJson('t5', 'المدرسه 2')}, status: 201)
      ..json('GET /tags', tagsJson([tagJson('t5', 'المدرسه 2')]));
    await tapVisible(tester, find.byKey(const Key('tag-save')));
    expect(tag('t5'), findsOneWidget);
  });

  testWidgets('what was added, renamed or deleted stays so when the tags cannot load again after it', (tester) async {
    final h = await openTags(tester);
    h.api.fails('GET /tags', 500, 'server_error');
    h.api.json('POST /tags', {'data': tagJson('t5', 'رمضان')}, status: 201);
    await tapVisible(tester, find.byKey(const Key('categories-add')));
    await type(tester, 'tag-name', 'رمضان');
    await tapVisible(tester, find.byKey(const Key('tag-save')));
    await scrollTo(tester, tag('t5'));

    h.api.json('PATCH /tags/t1', {'data': tagJson('t1', 'الجامعة')});
    await tapVisible(tester, tag('t1'));
    await type(tester, 'tag-name', 'الجامعة');
    await tapVisible(tester, find.byKey(const Key('tag-save')));
    await scrollTo(tester, find.text('الجامعة'));
    // The message stands over a row for a while.
    await tester.pump(const Duration(seconds: 10));
    await tester.pumpAndSettle();

    h.api.noContent('DELETE /tags/t2');
    await tapVisible(tester, tag('t2'));
    await tapVisible(tester, find.byKey(const Key('tag-delete')));
    await tester.tap(find.widgetWithText(AppButton, t('tags.delete')).last);
    await tester.pumpAndSettle();
    await scrollTo(tester, tag('t5'));
    expect(tag('t2'), findsNothing);
  });

  for (final (name, answer, sentence) in <(String, http.Response Function(), String)>[
    ('a lost answer', () => throw http.ClientException('lost'), 'categories.error.maybe_added'),
    (
      'a name that exists',
      () => FakeApi.error(422, 'validation_failed', '', {
        'fields': {
          'name': ['There is one already.'],
        },
      }),
      '',
    ),
  ]) {
    testWidgets('after $name the tags load again', (tester) async {
      final h = await openTags(tester);
      await tapVisible(tester, find.byKey(const Key('categories-add')));
      await type(tester, 'tag-name', 'رمضان');
      h.api
        ..json('GET /tags', tagsJson([tagJson('t5', 'رمضان')]))
        ..on('POST /tags', (_) => answer());
      await tapVisible(tester, find.byKey(const Key('tag-save')));
      expect(find.text(sentence.isEmpty ? 'There is one already.' : t(sentence)), findsOneWidget);
      await tester.tapAt(const Offset(10, 10));
      await tester.pumpAndSettle();
      await scrollTo(tester, tag('t5'));
    });
  }

  testWidgets('another workspace never sees the tags of the last one, also when its own do not load', (tester) async {
    final h = await openTags(
      tester,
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
    await scrollTo(tester, tag('t1'));
    h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP');
    await tester.pumpAndSettle();
    expect(find.text(t('error.generic')), findsOneWidget);
    expect(tag('t1'), findsNothing);
  });

  testWidgets('deleting warns that the tag leaves every entry, and only `can.delete` offers it', (tester) async {
    final h = await openTags(
      tester,
      prepare: (api) => api.json(
        'GET /tags',
        tagsJson([
          tagJson('t1', 'المدرسة'),
          tagJson('t2', 'الساحل', delete: false),
          tagJson('t3', 'لغيري', update: false, delete: false),
        ]),
      ),
    );
    await tapVisible(tester, tag('t3'));
    expect(find.byKey(const Key('tag-name')), findsNothing);
    await tapVisible(tester, tag('t2'));
    expect(find.byKey(const Key('tag-save')), findsOneWidget);
    expect(find.byKey(const Key('tag-delete')), findsNothing);
    await tester.tapAt(const Offset(10, 10));
    await tester.pumpAndSettle();

    await tapVisible(tester, tag('t1'));
    await tapVisible(tester, find.byKey(const Key('tag-delete')));
    expect(find.text(t('tags.delete_confirm')), findsOneWidget);
    h.api
      ..noContent('DELETE /tags/t1')
      ..json('GET /tags', tagsJson([tagJson('t2', 'الساحل')]));
    await tester.tap(find.widgetWithText(AppButton, t('tags.delete')).last);
    await tester.pumpAndSettle();
    expect(find.text(t('tags.deleted', params: {'name': 'المدرسة'})), findsOneWidget);
    expect(tag('t1'), findsNothing);
  });

  testWidgets('what the API refused does not come back while it is out of reach, nor from the phone', (tester) async {
    final h = await openTags(tester);
    expect(tag('t1'), findsOneWidget);
    expect(h.prefs.values['cache.tags.01WSHOME'], contains('t1'));

    h.api.fails('GET /tags', 403, 'forbidden', message: '');
    h.container.invalidate(tagFeedLoaderProvider(''));
    await tester.pumpAndSettle();
    expect(find.text(t('error.forbidden')), findsOneWidget);
    expect(h.prefs.values['cache.tags.01WSHOME'], isNot(contains('t1')));

    final late = Completer<http.Response>();
    h.api.on('GET /tags', (_) => late.future);
    h.container.invalidate(tagFeedLoaderProvider(''));
    await tester.pump();
    expect(tag('t1'), findsNothing, reason: 'also while it loads again');
    late.completeError(http.ClientException('lost'));
    await tester.pumpAndSettle();
    expect(tag('t1'), findsNothing);
    expect(find.text(t('error.forbidden')), findsOneWidget);
  });

  testWidgets('it is saved while a question is in front of the form: the form closes with it', (tester) async {
    final h = await openTags(tester);
    await tapVisible(tester, tag('t1'));
    await type(tester, 'tag-name', 'الحضانة');
    final late = Completer<http.Response>();
    h.api.on('PATCH /tags/t1', (_) => late.future);
    await tester.tap(find.byKey(const Key('tag-save')));
    await tester.pump();
    // Whatever opens above it.
    showAppConfirm(
      tester.element(find.byKey(const Key('tag-save'))),
      title: '?',
      message: 'above',
      confirmLabel: 'yes',
    ).ignore();
    await tester.pump(const Duration(seconds: 1));
    expect(find.text('above'), findsOneWidget);
    late.complete(FakeApi.jsonResponse({'data': tagJson('t1', 'الحضانة')}));
    await tester.pumpAndSettle();
    expect(find.text('above'), findsNothing);
    expect(find.byKey(const Key('tag-save')), findsNothing);
    expect(tag('t2'), findsOneWidget);
  });

  testWidgets('a viewer reads tags, also the last ones without a connection', (tester) async {
    final h = await openTags(
      tester,
      permissions: const ['categories.view'],
      prepare: (api) => api.json('GET /tags', tagsJson([tagJson('t1', 'المدرسة', update: false, delete: false)])),
    );
    expect(find.byKey(const Key('categories-add')), findsNothing);
    await tapVisible(tester, tag('t1'));
    expect(find.byKey(const Key('tag-name')), findsNothing);
    await tapVisible(tester, find.byKey(const ValueKey('segment-income')));
    h.api.offline = true;
    await tapVisible(tester, find.byKey(const ValueKey('segment-tags')));
    expect(find.text(t('home.offline')), findsOneWidget);
    await scrollTo(tester, tag('t1'));
  });
}
