import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/projects/projects_feature.dart' show duration;
import 'package:malyaty/features/time_tracking/presentation/time_form_screen.dart' show changeTime;
import 'package:malyaty/features/time_tracking/presentation/time_providers.dart' show lastProjectProvider;
import 'package:malyaty/features/time_tracking/time_tracking_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// Adding time, changing and deleting it.
void main() {
  const create = 'POST /time-entries';

  Future<TimeHarness> add(WidgetTester tester, {String language = 'ar', void Function(TimeHarness h)? prepare}) async {
    final h = TimeHarness(language: language);
    prepare?.call(h);
    await h.start(tester, addTime);
    return h;
  }

  Future<TimeHarness> edit(
    WidgetTester tester,
    String id, {
    String language = 'ar',
    void Function(TimeHarness h)? prepare,
  }) async {
    final h = TimeHarness(language: language);
    prepare?.call(h);
    await h.start(
      tester,
      (context) => changeTime(context, TimeEntry.fromJson(h.times.firstWhere((time) => time['id'] == id))),
    );
    return h;
  }

  Future<void> choose(WidgetTester tester, String project) async {
    await tapKey(tester, 'time-project');
    await tapKey(tester, 'pick-project-$project');
  }

  bool paid(WidgetTester tester) =>
      tester.widget<Switch>(find.descendant(of: byKey('time-billable'), matching: find.byType(Switch))).value;

  for (final language in ['ar', 'en']) {
    testWidgets('hours and minutes on a project, today ($language)', (tester) async {
      final h = await add(tester, language: language);
      await choose(tester, 'talks');
      await fill(tester, 'time-hours', '3');
      await fill(tester, 'time-minutes', '30');
      await fill(tester, 'time-note', ' اجتماع ');
      await tapKey(tester, 'time-save');
      // Which day it is in the workspace the API knows.
      expect(h.api.lastBody(create), {'project_id': 'talks', 'minutes': 210, 'note': 'اجتماع', 'billable': true});
      expect(find.text(h.s('time.added')), findsOneWidget);
      expect(byKey('time-save'), findsNothing);
      expect(tester.takeException(), isNull);
    });

    testWidgets('the form of time that is there ($language)', (tester) async {
      final h = await edit(tester, 't3', language: language);
      expect(fieldValue(tester, 'time-hours').text, '3');
      expect(fieldValue(tester, 'time-minutes').text, '30');
      await scrollTo(tester, byKey('time-delete'));
      expect(find.text(h.s('time.form.edit_title')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the quick action opens it', (tester) async {
    final h = TimeHarness();
    await h.pump(tester, small: true);
    await tapText(tester, t('time.quick'));
    expect(byKey('time-hours'), findsOneWidget);
  });

  testWidgets('the project of last time is there already, and its name is asked for again', (tester) async {
    final h = await add(tester);
    await choose(tester, 'talks');
    await fill(tester, 'time-minutes', '٩٠');
    await tapKey(tester, 'time-save');
    // Ninety minutes are an hour and a half, in either digits.
    expect(h.api.lastBody(create)['minutes'], 90);
    h.changeProject('talks', {'name': 'منى، كل شهر'});
    addTime(tester.element(find.byType(Scaffold).first)).ignore();
    await tester.pumpAndSettle();
    expect(inside('time-project', 'منى، كل شهر'), findsOneWidget);
  });

  testWidgets('an answer after a switch of the workspace leaves no project behind there', (tester) async {
    final h = await add(tester);
    await choose(tester, 'talks');
    await fill(tester, 'time-hours', '1');
    final answer = Completer<http.Response>();
    h.api.on(create, (_) => answer.future);
    await tester.tap(byKey('time-save'));
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    answer.complete(FakeApi.jsonResponse({'data': h.times.first}, 201));
    await tester.pumpAndSettle();
    expect(h.container.read(lastProjectProvider).value, isNull);
    expect(h.kept, isNot(contains('time.last_project')));
  });

  testWidgets('a project of last time that is gone is not offered', (tester) async {
    final h = await add(tester);
    await choose(tester, 'talks');
    await fill(tester, 'time-hours', '1');
    await tapKey(tester, 'time-save');
    h.projects = [...h.projects.where((project) => project['id'] != 'talks')];
    addTime(tester.element(find.byType(Scaffold).first)).ignore();
    await tester.pumpAndSettle();
    expect(inside('time-project', t('projects.picker.title')), findsOneWidget);
  });

  testWidgets('hours of a fixed price are not paid for, unless the person says so', (tester) async {
    await add(tester);
    await choose(tester, 'shop');
    expect(paid(tester), isFalse);
    await choose(tester, 'talks');
    expect(paid(tester), isTrue);
    await tapVisible(tester, find.descendant(of: byKey('time-billable'), matching: find.byType(Switch)));
    expect(paid(tester), isFalse);
    await choose(tester, 'talks');
    expect(paid(tester), isFalse);
  });

  testWidgets('what is missing or wrong is said at its field, and nothing is sent', (tester) async {
    final h = await add(tester);
    await tapKey(tester, 'time-save');
    expect(find.text(t('time.form.missing.project')), findsOneWidget);
    expect(inside('time-hours', t('time.form.missing.missing')), findsOneWidget);
    await choose(tester, 'talks');
    for (final (hours, minutes, field, says) in [
      ('1.5', '', 'hours', 'hours'),
      ('2', '75', 'minutes', 'minutes'),
      ('25', '', 'hours', 'long'),
    ]) {
      await fill(tester, 'time-hours', hours);
      await fill(tester, 'time-minutes', minutes);
      await tapKey(tester, 'time-save');
      expect(inside('time-$field', t('time.form.missing.$says')), findsOneWidget, reason: '$hours:$minutes');
    }
    expect(h.api.sent(create), isEmpty);
  });

  testWidgets('another day is chosen', (tester) async {
    final h = await add(tester);
    await choose(tester, 'talks');
    await tapKey(tester, 'time-day');
    await tester.tap(find.text('20').last);
    await tester.pumpAndSettle();
    await tapText(tester, MaterialLocalizations.of(tester.element(find.byType(DatePickerDialog))).okButtonLabel);
    expect(inside('time-day', t('time.weekday.7')), findsOneWidget);
    await fill(tester, 'time-hours', '1');
    await tapKey(tester, 'time-save');
    expect(h.api.lastBody(create)['worked_on'], '2026-12-20');
  });

  testWidgets('a lost answer is not sent again by itself, and the way to look is there', (tester) async {
    final h = await add(tester, prepare: (h) => h.api.fails(create, 502, 'bad_gateway'));
    await choose(tester, 'talks');
    await fill(tester, 'time-hours', '1');
    await tapKey(tester, 'time-save');
    expect(find.text(t('time.unsure.new')), findsOneWidget);
    await tapKey(tester, 'time-save');
    expect(h.api.sent(create), hasLength(1));
    await tapKey(tester, 'unsure-look');
    expect(byKey('time-sums'), findsOneWidget);
    await goBack(tester);
    await tapKey(tester, 'unsure-again');
    expect(h.api.sent(create), hasLength(2));
  });

  testWidgets('typed text is not lost without a question, and an empty form asks nothing', (tester) async {
    final h = await add(tester);
    await goBack(tester);
    expect(find.text(t('leave.title')), findsNothing);
    addTime(tester.element(find.byType(Scaffold).first)).ignore();
    await tester.pumpAndSettle();
    await fill(tester, 'time-note', 'عمل');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.stay'));
    expect(fieldValue(tester, 'time-note').text, 'عمل');
    expect(h.api.sent(create), isEmpty);
  });

  testWidgets('what the API refuses stands at its field', (tester) async {
    await add(
      tester,
      prepare: (h) => h.api.fails(
        create,
        422,
        'validation_failed',
        details: {
          'fields': {
            'worked_on': ['لم يأتِ هذا اليوم بعد.'],
          },
        },
      ),
    );
    await choose(tester, 'talks');
    await fill(tester, 'time-hours', '1');
    await tapKey(tester, 'time-save');
    expect(inside('time-day', 'لم يأتِ هذا اليوم بعد.'), findsOneWidget);
  });

  testWidgets('saved after the workspace changed it says nothing there', (tester) async {
    final h = await add(tester);
    final answer = Completer<http.Response>();
    h.api.on(create, (_) => answer.future);
    await choose(tester, 'talks');
    await fill(tester, 'time-hours', '1');
    await tester.tap(byKey('time-save'));
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pump(const Duration(seconds: 1));
    answer.complete(FakeApi.jsonResponse({'data': h.times.first}, 201));
    await tester.pumpAndSettle();
    expect(find.byType(SnackBar), findsNothing);
    expect(byKey('time-save'), findsNothing);
  });

  testWidgets('left while it is being saved, a refusal is still told', (tester) async {
    final h = await add(tester);
    final answer = Completer<http.Response>();
    h.api.on(create, (_) => answer.future);
    await choose(tester, 'talks');
    await fill(tester, 'time-hours', '1');
    await tester.tap(byKey('time-save'));
    await tester.pump();
    await tester.tap(find.byType(BackButton).hitTestable());
    await tester.pump(const Duration(seconds: 1));
    await tester.tap(find.text(t('leave.go')));
    await tester.pump(const Duration(seconds: 1));
    answer.complete(FakeApi.error(502, 'bad_gateway', 'No.'));
    await tester.pumpAndSettle();
    expect(find.text(t('time.unsure.new')), findsOneWidget);
  });

  // With no project yet ----------------------------------------------------------------------------------------

  testWidgets('with no project yet one is added on the way', (tester) async {
    final h = await add(tester, prepare: (h) => h.projects = []);
    await tapKey(tester, 'time-project');
    await tapKey(tester, 'project-picker-add');
    await fill(tester, 'project-name', 'تطبيق');
    await tapKey(tester, 'project-contact');
    await tapText(tester, 'شركة النور');
    await tapKey(tester, 'project-save');
    expect(inside('time-project', 'تطبيق'), findsOneWidget);
    await fill(tester, 'time-hours', '1');
    await tapKey(tester, 'time-save');
    expect(h.api.lastBody(create)['project_id'], h.projects.single['id']);
  });

  // Changing ---------------------------------------------------------------------------------------------------

  testWidgets('only what changed is sent, and the list follows', (tester) async {
    final h = await edit(tester, 't1');
    await fill(tester, 'time-hours', '2');
    await fill(tester, 'time-note', '');
    await tapKey(tester, 'time-save');
    expect(h.api.lastBody('PATCH /time-entries/t1'), {'minutes': 120, 'note': null});
    expect(find.text(t('common.saved')), findsOneWidget);
  });

  testWidgets('nothing changed: nothing is sent, and nothing is asked', (tester) async {
    final h = await edit(tester, 't1');
    await tapKey(tester, 'time-save');
    expect(h.api.sent('PATCH /time-entries/t1'), isEmpty);
    expect(byKey('time-save'), findsNothing);
  });

  testWidgets('time that went on an invoice meanwhile stays, and says why', (tester) async {
    await edit(tester, 't1', prepare: (h) => h.api.fails('PATCH /time-entries/t1', 409, 'time_entry_invoiced'));
    await fill(tester, 'time-hours', '2');
    await tapKey(tester, 'time-save');
    expect(find.text(t('time.error.invoiced')), findsOneWidget);
  });

  testWidgets('it is deleted after a question', (tester) async {
    final h = await edit(tester, 't1');
    await tapKey(tester, 'time-delete');
    expect(find.textContaining(duration(h.strings, 180)), findsOneWidget);
    await tapText(tester, t('time.remove.action'));
    expect(h.api.sent('DELETE /time-entries/t1'), hasLength(1));
    expect(find.text(t('time.removed')), findsOneWidget);
    expect(byKey('time-save'), findsNothing);
  });

  testWidgets('one that is gone already counts as deleted', (tester) async {
    await edit(tester, 't1', prepare: (h) => h.api.fails('DELETE /time-entries/t1', 404, 'not_found'));
    await tapKey(tester, 'time-delete');
    await tapText(tester, t('time.remove.action'));
    expect(find.text(t('time.removed')), findsOneWidget);
  });

  testWidgets('who may only delete it changes nothing', (tester) async {
    await edit(
      tester,
      't1',
      prepare: (h) => h.times = [
        {
          ...h.times.first,
          'can': {'update': false, 'delete': true},
        },
      ],
    );
    expect(byKey('time-hours'), findsNothing);
    expect(byKey('time-save'), findsNothing);
    expect(byKey('time-delete'), findsOneWidget);
  });
}
