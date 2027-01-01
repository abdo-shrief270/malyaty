import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/contacts/contacts_feature.dart' show contactsChangesProvider;
import 'package:malyaty/features/projects/projects_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// The screen of one project, and what is done there.
void main() {
  const one = 'GET /projects/shop';
  const earned = 'GET /projects/shop/profitability';

  Future<WorkHarness> open(
    WidgetTester tester, {
    String id = 'shop',
    String language = 'ar',
    List<String> permissions = workRights,
    void Function(WorkHarness h)? prepare,
  }) async {
    final h = WorkHarness(language: language, permissions: permissions);
    prepare?.call(h);
    await h.start(tester, (context) => openProject(context, id));
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('what it earned, what came in, what was spent and what is still to come ($language)', (tester) async {
      final h = await open(tester, language: language);
      expect(inside('project-earned', h.s('projects.earned.title')), findsOneWidget);
      expect(inside('project-earned', '8,500'), findsOneWidget);
      // 38 hours: whole pounds are enough.
      expect(inside('project-earned', '224'), findsOneWidget);
      expect(inside('project-tiles', '15,000'), findsOneWidget);
      expect(inside('project-tiles', '1,500'), findsOneWidget);
      expect(inside('project-tiles', '4,000'), findsOneWidget);
      await scrollTo(tester, byKey('project-notes'));
      expect(inside('project-notes', 'التسليم على ثلاث مراحل'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });

    testWidgets('the stages say where each stands ($language)', (tester) async {
      final h = await open(tester, language: language);
      await scrollTo(tester, byKey('stage-s4'));
      expect(inside('stage-s1', h.s('projects.stage.status.paid')), findsOneWidget);
      expect(inside('stage-s2', h.s('projects.stage.status.late')), findsOneWidget);
      expect(inside('stage-s2', '15,000'), findsOneWidget);
      expect(inside('stage-s2', h.s('projects.stage.part_paid', {'amount': ''}).trim()), findsOneWidget);
      expect(inside('stage-s4', h.s('projects.stage.status.draft')), findsOneWidget);
      expect(inside('stage-s4', h.s('work.draft_invoice')), findsNothing);
      // A stage that is paid, partly paid or on a draft is not taken back or asked for again.
      for (final id in ['s1', 's2', 's4']) {
        expect(byKey('stage-done-$id'), findsNothing);
        expect(byKey('stage-undo-$id'), findsNothing);
      }
      expect(byKey('stage-done-s3'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a project that cost more than it brought in says that, and names no price of an hour', (tester) async {
    final h = await open(
      tester,
      prepare: (h) => h.api.json(earned, earnedJson(income: 100000, expenses: 150000, perHour: -1300)),
    );
    expect(inside('project-earned', h.s('projects.earned.lost')), findsOneWidget);
    expect(inside('project-earned', '500'), findsOneWidget);
    expect(inside('project-earned', '13'), findsNothing);
  });

  testWidgets('what could not be converted is named', (tester) async {
    await open(tester, prepare: (h) => h.api.json(earned, earnedJson(converted: true, unconverted: ['USD'])));
    expect(inside('project-earned', 'USD'), findsOneWidget);
  });

  testWidgets('without the right to transactions there is no money of theirs, and nobody asks for it', (tester) async {
    final h = await open(tester, permissions: [...workRights]..remove('transactions.view'));
    expect(byKey('project-earned'), findsNothing);
    expect(byKey('project-tiles'), findsOneWidget);
    expect(h.api.sent(earned), isEmpty);
    await scrollTo(tester, byKey('project-delete'));
    expect(byKey('project-spending'), findsNothing);
  });

  testWidgets('a viewer reads all of it and changes nothing', (tester) async {
    final h = await open(tester, permissions: workViewerRights);
    expect(byKey('project-status'), findsNothing);
    expect(byKey('project-invoice'), findsNothing);
    await scrollTo(tester, byKey('project-notes'));
    for (final key in ['project-edit', 'project-delete', 'stage-done-s3']) {
      expect(byKey(key), findsNothing);
    }
    expect(find.text(h.s('projects.stage.add_title')), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('it is loading, fails, and comes when it is tried again', (tester) async {
    final answer = Completer<http.Response>();
    final h = WorkHarness();
    h.api.on(one, (_) => answer.future);
    await h.start(tester, (context) => openProject(context, 'shop'));
    expect(find.bySemanticsLabel(t('common.loading')), findsWidgets);
    answer.complete(FakeApi.error(500, 'server_error', 'No.'));
    await tester.pumpAndSettle();
    h.api.json(one, {'data': h.projectOf('shop')});
    await tapText(tester, t('common.try_again'));
    expect(byKey('project-earned'), findsOneWidget);
  });

  testWidgets('one that was deleted elsewhere says so, and the lists load again', (tester) async {
    await open(tester, prepare: (h) => h.projects = [...h.projects.skip(1)]);
    expect(find.text(t('projects.gone')), findsOneWidget);
    expect(byKey('project-edit'), findsNothing);
  });

  testWidgets('it closes when the workspace changes', (tester) async {
    final h = await open(tester);
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(find.textContaining('متجر النور'), findsNothing);
  });

  testWidgets('a payment recorded elsewhere is right here at once', (tester) async {
    final h = await open(tester);
    h.setStages('shop', [stageJson('s1', 'التصميم', 2500000, status: 'paid')]);
    h.container.read(contactsChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(inside('project-tiles', '25,000'), findsOneWidget);
  });

  testWidgets('the client opens from here', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'project-contact');
    expect(h.api.sent('GET /contacts/nour'), isNotEmpty);
  });

  // The status -------------------------------------------------------------------------------------------------

  testWidgets('the status changes in two taps', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'project-status');
    await tapKey(tester, 'pick-status-done');
    expect(h.api.lastBody('PATCH /projects/shop'), {'status': 'done'});
    expect(inside('project-status', t('projects.status.done')), findsOneWidget);
    expect(find.text(t('common.saved')), findsOneWidget);
  });

  testWidgets('a status that did not arrive is told, and the old one stands', (tester) async {
    await open(tester, prepare: (h) => h.api.fails('PATCH /projects/shop', 500, 'server_error'));
    await tapKey(tester, 'project-status');
    await tapKey(tester, 'pick-status-done');
    expect(inside('project-status', t('projects.status.active')), findsOneWidget);
    expect(find.text(t('projects.unsure.act')), findsOneWidget);
  });

  // Deleting ---------------------------------------------------------------------------------------------------

  testWidgets('it is deleted after a question', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'project-delete');
    await tapText(tester, t('common.cancel'));
    expect(h.api.sent('DELETE /projects/shop'), isEmpty);
    await tapKey(tester, 'project-delete');
    await tapText(tester, t('projects.remove.action'));
    expect(h.api.sent('DELETE /projects/shop'), hasLength(1));
    expect(byKey('project-tiles'), findsNothing);
    expect(find.text(t('projects.remove.done')), findsOneWidget);
  });

  testWidgets('why it cannot be deleted stands there', (tester) async {
    await open(tester, prepare: (h) => h.api.fails('DELETE /projects/shop', 409, 'project_in_use'));
    await tapKey(tester, 'project-delete');
    await tapText(tester, t('projects.remove.action'));
    expect(find.text(t('projects.error.in_use')), findsOneWidget);
    expect(byKey('project-delete'), findsOneWidget);
  });

  // The stages -------------------------------------------------------------------------------------------------

  const done = 'POST /projects/shop/milestones/s3/due';

  testWidgets('"It is done" asks for its money, and it can be taken back', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'stage-done-s3');
    expect(h.api.sent(done), hasLength(1));
    expect(h.api.sent(done).single.headers['Idempotency-Key'], isNotEmpty);
    expect(find.textContaining('15,000'), findsWidgets);
    expect(inside('stage-s3', t('projects.stage.status.due')), findsOneWidget);
    await waitForMessage(tester);
    await tapKey(tester, 'stage-undo-s3');
    expect(find.text(t('projects.stage.undone')), findsOneWidget);
    expect(byKey('stage-done-s3'), findsOneWidget);
  });

  testWidgets('a lost answer is looked up: what happened is told, and nothing is asked for twice', (tester) async {
    final h = await open(tester);
    h.api.on(done, (_) {
      h.setStages('shop', [
        for (final s in h.stagesOf('shop')) s['id'] == 's3' ? stageJson('s3', 'الإطلاق', 1500000, status: 'due') : s,
      ]);
      return FakeApi.error(502, 'bad_gateway', 'No.');
    });
    await tapKey(tester, 'stage-done-s3');
    expect(inside('stage-s3', t('projects.stage.status.due')), findsOneWidget);
    expect(find.text(t('projects.unsure.act')), findsNothing);
    // Somebody undoes it on the web. Done once more it is another request, which the API must not answer with the first.
    await waitForMessage(tester);
    h.setStages('shop', [
      for (final s in h.stagesOf('shop')) s['id'] == 's3' ? stageJson('s3', 'الإطلاق', 1500000) : s,
    ]);
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    await tapKey(tester, 'stage-done-s3');
    expect({for (final request in h.api.sent(done)) request.headers['Idempotency-Key']}, hasLength(2));
  });

  testWidgets('a lost answer that did nothing is told, and is sent again with the same key', (tester) async {
    final h = await open(tester);
    h.api.fails(done, 502, 'bad_gateway');
    await tapKey(tester, 'stage-done-s3');
    expect(find.text(t('projects.unsure.act')), findsOneWidget);
    await tapKey(tester, 'stage-done-s3');
    expect({for (final request in h.api.sent(done)) request.headers['Idempotency-Key']}, hasLength(1));
  });

  for (final (code, says) in [
    ('milestone_not_planned', 'projects.error.stage_not_planned'),
    ('idempotency_in_progress', 'projects.error.in_progress'),
  ]) {
    testWidgets('$code is said in words at the stage', (tester) async {
      await open(tester, prepare: (h) => h.api.fails(done, 409, code));
      await tapKey(tester, 'stage-done-s3');
      await scrollTo(tester, find.text(t(says)));
      expect(find.text(t(says)), findsOneWidget);
    });
  }

  testWidgets('a stage with a payment is not taken back, and says why', (tester) async {
    await open(
      tester,
      prepare: (h) => h
        ..setStages('shop', [stageJson('s3', 'الإطلاق', 1500000, status: 'due')])
        ..api.fails('POST /projects/shop/milestones/s3/undo', 409, 'due_has_payments'),
    );
    await tapKey(tester, 'stage-undo-s3');
    expect(find.text(t('projects.error.stage_has_payments')), findsOneWidget);
  });

  testWidgets('a stage is added, and typed text is not lost without a question', (tester) async {
    final h = await open(tester);
    await tapText(tester, t('projects.stage.add_title'));
    await tapKey(tester, 'stage-save');
    expect(find.text(t('projects.stage.missing_title')), findsOneWidget);
    expect(h.api.sent('POST /projects/shop/milestones'), isEmpty);
    await fill(tester, 'stage-title', 'الصيانة');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.stay'));
    await fill(tester, 'stage-amount', '1500.50');
    await tapKey(tester, 'stage-save');
    expect(h.api.lastBody('POST /projects/shop/milestones'), {'title': 'الصيانة', 'amount': money(150050)});
    await scrollTo(tester, byKey('stage-made5'));
    expect(inside('stage-made5', 'الصيانة'), findsOneWidget);
  });

  testWidgets('a new stage with a lost answer is not added twice by itself', (tester) async {
    final h = await open(tester);
    const route = 'POST /projects/shop/milestones';
    h.api.fails(route, 500, 'server_error');
    await tapText(tester, t('projects.stage.add_title'));
    await fill(tester, 'stage-title', 'الصيانة');
    await fill(tester, 'stage-amount', '100');
    await tapKey(tester, 'stage-save');
    expect(find.text(t('projects.stage.unsure_new')), findsOneWidget);
    await tapKey(tester, 'stage-save');
    expect(h.api.sent(route), hasLength(1));
    await tapKey(tester, 'unsure-again');
    expect(h.api.sent(route), hasLength(2));
  });

  testWidgets('a stage changes, and only what changed is sent', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'stage-s3');
    await fill(tester, 'stage-amount', '20000');
    await tapKey(tester, 'stage-save');
    expect(h.api.lastBody('PATCH /projects/shop/milestones/s3'), {'amount': money(2000000)});
    expect(inside('stage-s3', '20,000'), findsOneWidget);
  });

  testWidgets('opening a stage and going back asks nothing', (tester) async {
    await open(tester);
    await tapKey(tester, 'stage-s3');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsNothing);
    expect(byKey('stage-title'), findsNothing);
  });

  testWidgets('the amount of a stage on a draft stays, and says why', (tester) async {
    await open(tester, prepare: (h) => h.api.fails('PATCH /projects/shop/milestones/s4', 409, 'milestone_on_invoice'));
    await tapKey(tester, 'stage-s4');
    expect(byKey('stage-delete'), findsNothing);
    await fill(tester, 'stage-amount', '9');
    await tapKey(tester, 'stage-save');
    expect(find.text(t('projects.error.stage_on_invoice')), findsOneWidget);
  });

  testWidgets('a planned stage is deleted after a question', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'stage-s3');
    await tapKey(tester, 'stage-delete');
    await tapText(tester, t('projects.stage.remove'));
    expect(h.api.sent('DELETE /projects/shop/milestones/s3'), hasLength(1));
    expect(byKey('stage-s3'), findsNothing);
    expect(byKey('project-stages'), findsOneWidget);
  });

  testWidgets('hidden amounts stay hidden in the form of a stage until they are asked for', (tester) async {
    await open(tester, prepare: (h) => h.hideBalances());
    await tapKey(tester, 'stage-s3');
    expect(byKey('stage-amount'), findsNothing);
    await tapKey(tester, 'stage-amount-hidden');
    expect(byKey('stage-amount'), findsOneWidget);
  });

  testWidgets('what is left while it is being saved is still told', (tester) async {
    final h = await open(tester);
    final answer = Completer<http.Response>();
    h.api.on(done, (_) => answer.future);
    await scrollTo(tester, byKey('stage-done-s3'));
    await tester.tap(byKey('stage-done-s3'));
    await tester.pump();
    await tester.tap(find.byType(BackButton).hitTestable());
    await tester.pump(const Duration(seconds: 1));
    answer.complete(FakeApi.error(409, 'milestone_not_planned', 'No.'));
    await tester.pumpAndSettle();
    expect(find.textContaining(t('projects.error.stage_not_planned')), findsOneWidget);
  });

  testWidgets('an answer from the workspace before says nothing in the next one', (tester) async {
    final h = await open(tester);
    final answer = Completer<http.Response>();
    h.api.on(done, (_) => answer.future);
    await scrollTo(tester, byKey('stage-done-s3'));
    await tester.tap(byKey('stage-done-s3'));
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pump(const Duration(seconds: 1));
    answer.complete(FakeApi.jsonResponse({'data': stageJson('s3', 'الإطلاق', 1500000, status: 'due')}));
    await tester.pumpAndSettle();
    expect(find.byType(SnackBar), findsNothing);
  });

  // Invoices ---------------------------------------------------------------------------------------------------

  const withInvoices = [...workRights, 'invoicing.view', 'invoicing.create'];

  testWidgets('a project, a stage and an invoice lead to invoicing where it is', (tester) async {
    final billed = <String>[];
    final opened = <String>[];
    final h = WorkHarness(permissions: withInvoices)
      ..nav.add({'key': 'invoices', 'route': '/app/invoices', 'icon': 'file-text'});
    await h.pump(tester, small: true);
    h.container
        .read(billWorkProvider.notifier)
        .handIn(
          (context, {required project, milestoneIds = const [], withTime = false}) =>
              billed.add('${project.id} $milestoneIds $withTime'),
        );
    h.container.read(openInvoiceProvider.notifier).handIn((context, id) => opened.add(id));
    openProject(tester.element(find.byType(Scaffold).first), 'shop').ignore();
    await tester.pumpAndSettle();
    await tapKey(tester, 'project-invoice');
    await tapKey(tester, 'stage-bill-s3');
    await tapKey(tester, 'stage-invoice-s4');
    expect(billed, ['shop [] false', 'shop [s3] false']);
    expect(opened, ['i1']);
    // The second stage is paid in part.
    expect(byKey('stage-bill-s2'), findsNothing);
  });

  testWidgets('with invoicing off nothing leads there', (tester) async {
    final h = WorkHarness();
    await h.pump(tester, small: true);
    h.container
        .read(billWorkProvider.notifier)
        .handIn((context, {required project, milestoneIds = const [], withTime = false}) {});
    openProject(tester.element(find.byType(Scaffold).first), 'shop').ignore();
    await tester.pumpAndSettle();
    expect(byKey('project-invoice'), findsNothing);
    await scrollTo(tester, byKey('stage-s3'));
    expect(byKey('stage-bill-s3'), findsNothing);
  });
}
