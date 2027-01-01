import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/projects/presentation/project_form_screen.dart' show changeProject;
import 'package:malyaty/features/projects/projects_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// A new project, and changing one.
void main() {
  const create = 'POST /projects';
  const change = 'PATCH /projects/shop';

  Future<WorkHarness> add(
    WidgetTester tester, {
    String language = 'ar',
    List<String> permissions = workRights,
    void Function(WorkHarness h)? prepare,
    void Function(Project? project)? onResult,
  }) async {
    final h = WorkHarness(language: language, permissions: permissions);
    prepare?.call(h);
    await h.start(tester, addProject, onResult: onResult);
    return h;
  }

  Future<WorkHarness> edit(
    WidgetTester tester, {
    String id = 'shop',
    String language = 'ar',
    void Function(WorkHarness h)? prepare,
  }) async {
    final h = WorkHarness(language: language);
    prepare?.call(h);
    await h.start(tester, (context) => changeProject(context, Project.fromJson(h.projectOf(id)!)));
    return h;
  }

  Future<void> client(WidgetTester tester, String name) async {
    await tapKey(tester, 'project-contact');
    await tapText(tester, name);
  }

  for (final language in ['ar', 'en']) {
    testWidgets('a project for a fixed price ($language)', (tester) async {
      Project? added;
      final h = await add(tester, language: language, onResult: (project) => added = project);
      await fill(tester, 'project-name', 'تطبيق التوصيل');
      await client(tester, 'شركة النور');
      await fill(tester, 'contract_amount', '12500.50');
      await tapKey(tester, 'project-save');
      expect(h.api.lastBody(create), {
        'name': 'تطبيق التوصيل',
        'contact_id': 'nour',
        'status': 'active',
        'billing_type': 'fixed',
        'currency': 'EGP',
        'contract_amount': money(1250050),
      });
      expect(added?.name, 'تطبيق التوصيل');
      expect(find.text(h.s('projects.added')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });

    testWidgets('every field of it, on a small phone with large text ($language)', (tester) async {
      final h = await add(tester, language: language);
      await fill(tester, 'project-name', 'تطبيق');
      await client(tester, 'منى السيد');
      await tapKey(tester, 'project-more');
      await tapKey(tester, 'status-lead');
      await fill(tester, 'hourly_rate', '300');
      await fill(tester, 'budget', '1000');
      await fill(tester, 'project-notes', 'بعد العيد');
      await tapKey(tester, 'project-save');
      expect(h.api.lastBody(create), {
        'name': 'تطبيق',
        'contact_id': 'mona',
        'status': 'lead',
        'billing_type': 'fixed',
        'currency': 'EGP',
        'hourly_rate': money(30000),
        'budget': money(100000),
        'notes': 'بعد العيد',
      });
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('by the hour it needs the price of an hour, and says what was switched on', (tester) async {
    final h = await add(tester, prepare: (h) => h.switchesOn = ['time_tracking']);
    await fill(tester, 'project-name', 'استشارات');
    await client(tester, 'شركة النور');
    await fill(tester, 'contract_amount', '700');
    await tapKey(tester, 'billing-hourly');
    await tapKey(tester, 'project-save');
    expect(find.text(t('projects.form.missing.rate')), findsOneWidget);
    expect(h.api.sent(create), isEmpty);
    await fill(tester, 'hourly_rate', '450');
    final asked = h.api.sent('GET /me/capabilities').length;
    h.api.json('PATCH /modules/time_tracking', {'data': <String, Object?>{}});
    await tapKey(tester, 'project-save');
    // The price that was typed before is of no use to a project by the hour.
    expect(h.api.lastBody(create).containsKey('contract_amount'), isFalse);
    expect(h.api.lastBody(create)['hourly_rate'], money(45000));
    expect(h.api.sent('GET /me/capabilities').length, greaterThan(asked));
    expect(find.textContaining(t('modules.time_tracking.name')), findsOneWidget);
    await tester.tap(find.text(t('projects.modules.undo')));
    await tester.pumpAndSettle();
    expect(h.api.lastBody('PATCH /modules/time_tracking'), {'enabled': false});
  });

  testWidgets('what is missing is said at its field', (tester) async {
    final h = await add(tester);
    await tapKey(tester, 'project-save');
    expect(find.text(t('projects.form.missing.name')), findsOneWidget);
    expect(find.text(t('projects.form.missing.contact')), findsOneWidget);
    expect(h.api.sent(create), isEmpty);
  });

  testWidgets('what the API refuses stands at its field, also where it was folded away', (tester) async {
    final h = await add(
      tester,
      prepare: (h) => h.api.fails(
        create,
        422,
        'validation_failed',
        details: {
          'fields': {
            'ends_on': ['لا ينتهي المشروع قبل بدايته.'],
          },
        },
      ),
    );
    await fill(tester, 'project-name', 'تطبيق');
    await client(tester, 'شركة النور');
    await tapKey(tester, 'project-save');
    expect(h.api.sent(create), hasLength(1));
    expect(inside('project-ends_on', 'لا ينتهي المشروع قبل بدايته.'), findsOneWidget);
  });

  testWidgets('a lost answer is not sent again by itself, and the way to look is there', (tester) async {
    final h = await add(tester, prepare: (h) => h.api.fails(create, 502, 'bad_gateway'));
    await fill(tester, 'project-name', 'تطبيق');
    await client(tester, 'شركة النور');
    await tapKey(tester, 'project-save');
    expect(find.text(t('projects.unsure.new')), findsOneWidget);
    await tapKey(tester, 'project-save');
    expect(h.api.sent(create), hasLength(1));
    await tapKey(tester, 'unsure-look');
    expect(byKey('projects-all'), findsOneWidget);
    await goBack(tester);
    expect(fieldValue(tester, 'project-name').text, 'تطبيق');
    h.api.on(
      create,
      (_) => FakeApi.jsonResponse({
        'data': h.projectOf('shop'),
        'meta': {'modules_enabled': <String>[]},
      }, 201),
    );
    await tapKey(tester, 'unsure-again');
    expect(h.api.sent(create), hasLength(2));
    expect(byKey('project-save'), findsNothing);
  });

  testWidgets('typed text is not lost without a question', (tester) async {
    await add(tester);
    await fill(tester, 'project-name', 'تطبيق');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.unsaved'));
    expect(byKey('project-name'), findsNothing);
  });

  testWidgets('a wrong amount is said, and nothing is sent', (tester) async {
    final h = await add(tester);
    await fill(tester, 'project-name', 'تطبيق');
    await client(tester, 'شركة النور');
    await fill(tester, 'contract_amount', '12.345');
    await tapKey(tester, 'project-save');
    expect(h.api.sent(create), isEmpty);
    expect(tester.takeException(), isNull);
  });

  testWidgets('a project saved after the workspace changed says nothing there', (tester) async {
    final h = await add(tester);
    final answer = Completer<http.Response>();
    h.api.on(create, (_) => answer.future);
    await fill(tester, 'project-name', 'تطبيق');
    await client(tester, 'شركة النور');
    await tester.tap(byKey('project-save'));
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pump(const Duration(seconds: 1));
    answer.complete(FakeApi.error(422, 'validation_failed', 'No.'));
    await tester.pumpAndSettle();
    expect(find.byType(SnackBar), findsNothing);
    expect(byKey('project-name'), findsNothing);
  });

  // Changing ---------------------------------------------------------------------------------------------------

  for (final language in ['ar', 'en']) {
    testWidgets('only what changed is sent ($language)', (tester) async {
      final h = await edit(tester, language: language);
      await fill(tester, 'project-name', 'متجر النور ٢');
      await fill(tester, 'budget', '');
      await tapKey(tester, 'project-save');
      expect(h.api.lastBody(change), {'name': 'متجر النور ٢', 'budget': null});
      expect(find.text(h.s('common.saved')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('once its client was asked for money, client and currency stay', (tester) async {
    final h = await edit(tester);
    expect(byKey('project-billed'), findsOneWidget);
    await tapKey(tester, 'project-contact');
    expect(byKey('project-save'), findsOneWidget);
    expect(h.api.sent('GET /contacts'), isEmpty);
  });

  testWidgets('nothing changed: nothing is sent, and nothing is asked', (tester) async {
    final h = await edit(tester);
    await tapKey(tester, 'project-save');
    expect(h.api.sent(change), isEmpty);
    expect(byKey('project-save'), findsNothing);
  });

  testWidgets('it becomes one by the hour, and the price goes', (tester) async {
    final h = await edit(tester);
    await tapKey(tester, 'billing-hourly');
    await fill(tester, 'hourly_rate', '500');
    await tapKey(tester, 'project-save');
    expect(h.api.lastBody(change), {'billing_type': 'hourly', 'contract_amount': null, 'hourly_rate': money(50000)});
  });

  testWidgets('a refusal is said in words, and what was typed stays', (tester) async {
    await edit(tester, prepare: (h) => h.api.fails(change, 409, 'project_is_billed'));
    await fill(tester, 'project-name', 'اسم آخر');
    await tapKey(tester, 'project-save');
    expect(find.text(t('projects.error.is_billed')), findsOneWidget);
    expect(fieldValue(tester, 'project-name').text, 'اسم آخر');
  });

  testWidgets('a change with a lost answer can be saved again', (tester) async {
    final h = await edit(tester, prepare: (h) => h.api.fails(change, 500, 'server_error'));
    await fill(tester, 'project-name', 'اسم آخر');
    await tapKey(tester, 'project-save');
    expect(find.text(t('projects.unsure.change')), findsOneWidget);
    await tapKey(tester, 'project-save');
    expect(h.api.sent(change), hasLength(2));
  });

  testWidgets('hidden amounts stay hidden until they are asked for', (tester) async {
    await edit(tester, prepare: (h) => h.hideBalances());
    expect(byKey('contract_amount'), findsNothing);
    await tapKey(tester, 'contract_amount-hidden');
    expect(byKey('contract_amount'), findsOneWidget);
  });
}
