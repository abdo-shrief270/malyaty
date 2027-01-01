import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

Finder figure(String text) => find.textContaining(text, findRichText: true);

/// Answers the question on the screen.
Future<void> say(WidgetTester tester, String key) async {
  await tester.tap(find.text(t(key)).last);
  await tester.pumpAndSettle();
}

void main() {
  group('the list', () {
    for (final language in ['ar', 'en']) {
      testWidgets('has two sides, the total of the API and lateness in words ($language)', (tester) async {
        final h = ContactsHarness(language: language);
        await h.go(tester, 'dues');
        expect(find.text(t('dues.total_receivable', language: language)), findsOneWidget);
        expect(figure('6,500'), findsOneWidget);
        await scrollTo(tester, byKey('due-d1'));
        expect(
          find.text(
            t('dues.late', language: language, params: {'date': language == 'ar' ? '1 ديسمبر 2026' : 'Dec 1, 2026'}),
          ),
          findsOneWidget,
        );
        await scrollTo(tester, byKey('due-d2'));
        expect(find.text(t('dues.partly', language: language)), findsOneWidget);
        expect(byKey('due-d3'), findsNothing);
        await tapVisible(tester, byKey('direction-payable'));
        expect(find.text(t('dues.total_payable', language: language)), findsOneWidget);
        await scrollTo(tester, byKey('due-d3'));
        expect(find.text(t('dues.no_day', language: language)), findsOneWidget);
        expect(h.api.sent('GET /dues').first.url.queryParameters, {
          'limit': '50',
          'sort': 'due_on',
          'filter[direction]': 'receivable',
          'filter[status]': 'open,partial',
        });
      });
    }

    testWidgets('a converted total is marked, and currencies without a rate are named', (tester) async {
      final h = ContactsHarness();
      h.totals = totalsJson(receivable: 9007199254740991, converted: true, unconverted: ['IRR', 'KWD']);
      await h.go(tester, 'dues');
      expect(find.text('≈'), findsOneWidget);
      expect(find.text(t('balance.converted')), findsOneWidget);
      expect(find.textContaining('IRR، د.ك'), findsOneWidget);
      expect(figure('90,071,992,547,409.91'), findsOneWidget);
    });

    testWidgets('filters by what became of them; paid ones add up to what was paid, cancelled ones to nothing', (
      tester,
    ) async {
      final h = ContactsHarness();
      h.owed = [
        ...h.owed,
        dueJson('p1', title: 'قديم', amount: 30000, settled: 30000, status: 'settled'),
        dueJson('x1', title: 'ملغى', amount: 70000, status: 'cancelled'),
      ];
      await h.go(tester, 'dues');
      await tapVisible(tester, byKey('dues-overdue'));
      expect(h.api.sent('GET /dues').last.url.queryParameters, containsPair('filter[overdue]', 'true'));
      await scrollTo(tester, byKey('due-d1'));
      expect(byKey('due-d2'), findsNothing);
      await tapVisible(tester, byKey('dues-settled'));
      expect(find.text(t('dues.total_paid_receivable')), findsOneWidget);
      await scrollTo(tester, byKey('due-p1'));
      await tapVisible(tester, byKey('dues-cancelled'));
      await scrollTo(tester, byKey('due-x1'));
      expect(byKey('dues-total'), findsNothing);
    });

    testWidgets('kind and days are picked in a sheet, said in words and cleared', (tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'dues');
      await tapVisible(tester, byKey('dues-filter'));
      await tapVisible(tester, byKey('filter-kind'));
      await tapVisible(tester, find.text(t('dues.kind.loan')));
      await tapVisible(tester, byKey('filter-from'));
      await tapVisible(tester, find.text('10').first);
      await tester.tap(
        find.text(MaterialLocalizations.of(tester.element(find.byType(DatePickerDialog))).okButtonLabel),
      );
      await tester.pumpAndSettle();
      await tapVisible(tester, byKey('filter-apply'));
      final asked = h.api.sent('GET /dues').last.url.queryParameters;
      expect(asked, containsPair('filter[kind]', 'loan'));
      expect(asked, containsPair('filter[due_on][from]', '2026-12-10'));
      expect(asked, isNot(contains('filter[due_on][to]')));
      expect(tester.widget<Text>(byKey('dues-chosen')).data, contains(t('dues.kind.loan')));
      expect(find.text(t('dues.empty_filter')), findsOneWidget);
      await tapVisible(tester, byKey('dues-filter-clear'));
      expect(byKey('dues-chosen'), findsNothing);
      await scrollTo(tester, byKey('due-d1'));
    });

    testWidgets('empty sides say what to record there', (tester) async {
      final h = ContactsHarness()..owed = [];
      await h.go(tester, 'dues');
      await scrollTo(tester, find.text(t('dues.empty_receivable')));
      expect(byKey('dues-total'), findsNothing);
      await tapVisible(tester, byKey('direction-payable'));
      await scrollTo(tester, find.text(t('dues.empty_payable')));
    });

    testWidgets('works without the right to see contacts, and says why nothing can be recorded', (tester) async {
      final h = ContactsHarness(permissions: dueRights)..knowsDue('d1');
      await h.go(tester, 'dues');
      expect(byKey('dues-add'), findsNothing);
      await scrollTo(tester, find.text(t('dues.needs_contacts')));
      await tapVisible(tester, byKey('due-d1'));
      await tapVisible(tester, byKey('due-contact'));
      // The name is there, but it opens nothing.
      expect(byKey('due-edit'), findsOneWidget);
      expect(h.api.requests.where((r) => r.url.path.contains('/contacts')), isEmpty);
    });

    testWidgets('a refusal says so and empties what was kept; an error can be tried again', (tester) async {
      final h = ContactsHarness();
      h.prefs.values['cache.dues.receivable.01USER.01WSHOME'] = '{"data":[{"id":"x","title":"قديم جدًا"}]}';
      h.api.fails('GET /dues', 403, 'forbidden', message: '');
      await h.go(tester, 'dues');
      expect(find.text(t('error.forbidden')), findsOneWidget);
      expect(byKey('dues-add'), findsNothing);
      expect(h.kept, isNot(contains('قديم جدًا')));
    });

    testWidgets('what the API refused does not come back while it is out of reach', (tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'dues');
      await scrollTo(tester, byKey('due-d1'));
      h.api.fails('GET /dues', 403, 'forbidden', message: '');
      h.container.read(contactsChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      expect(find.text(t('error.forbidden')), findsOneWidget);

      final late = Completer<http.Response>();
      h.api.on('GET /dues', (_) => late.future);
      h.container.read(contactsChangesProvider.notifier).reload();
      await tester.pump();
      expect(byKey('due-d1'), findsNothing, reason: 'also while it loads again');
      late.completeError(http.ClientException('lost'));
      await tester.pumpAndSettle();
      expect(byKey('due-d1'), findsNothing);
      expect(find.text(t('error.forbidden')), findsOneWidget);

      h.api.on('GET /dues', (request) => FakeApi.jsonResponse(h.duesPage(request.url.queryParameters)));
      h.container.read(contactsChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      await scrollTo(tester, byKey('due-d1'));
    });

    testWidgets('a viewer changes nothing', (tester) async {
      final h = ContactsHarness(permissions: viewerRights)..knowsDue('d1');
      await h.go(tester, 'dues');
      expect(byKey('dues-add'), findsNothing);
      await scrollTo(tester, find.text(t('dues.read_only')));
      await tapVisible(tester, byKey('due-d1'));
      for (final key in ['due-edit', 'due-cancel', 'due-delete', 'attachment-add']) {
        expect(byKey(key), findsNothing);
      }
    });

    testWidgets('offline it shows the last list, which holds no note, file or link', (tester) async {
      final h = ContactsHarness();
      h.owed = [
        dueJson('d1', notes: secretNote, files: [fileJson('f1', 'عقد سري.pdf')]),
      ];
      await h.go(tester, 'dues');
      for (final secret in [secretNote, linkSecret, 'download_url', 'عقد سري']) {
        expect(h.kept, isNot(contains(secret)));
      }
      final later = ContactsHarness()..prefs.values.addAll(h.prefs.values);
      later.api.fails('GET /dues', 500, 'server_error');
      await later.go(tester, 'dues');
      await scrollTo(tester, find.text(t('home.offline')));
      await scrollTo(tester, byKey('due-d1'));
      // The other side was never seen.
      await tapVisible(tester, byKey('direction-payable'));
      await scrollTo(tester, find.text(t('common.try_again')));
    });

    testWidgets('another workspace starts with its own, also when an answer is late', (tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'dues');
      await tapVisible(tester, byKey('direction-payable'));
      final late = Completer<http.Response>();
      h.api.on(
        'GET /dues',
        (request) => request.headers['X-Workspace-Id'] == '01WSHOME'
            ? late.future
            : FakeApi.jsonResponse(pageJson(const [], totals: totalsJson())),
      );
      await tester.tap(byKey('direction-receivable'));
      await tester.pump(const Duration(milliseconds: 100));
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      late.complete(FakeApi.jsonResponse(h.duesPage(const {})));
      await tester.pumpAndSettle();
      await tester.tap(byKey('nav-dues'));
      await tester.pumpAndSettle();
      await scrollTo(tester, find.text(t('dues.empty_receivable')));
      expect(find.text('منى السيد'), findsNothing);
      expect(h.prefs.values['cache.dues.receivable.01USER.01WSSHOP'], isNot(contains('منى')));
    });

    testWidgets('hidden balances stay hidden, on the screen of a due too', (tester) async {
      final h = ContactsHarness()
        ..hideBalances()
        ..knowsDue('d2');
      await h.go(tester, 'dues');
      await scrollTo(tester, byKey('due-d2'));
      for (final hidden in ['6,500', '5,000', '1,500']) {
        expect(figure(hidden), findsNothing);
      }
      await tapVisible(tester, byKey('due-d2'));
      for (final hidden in ['1,500', '500', '2,000']) {
        expect(figure(hidden), findsNothing);
      }
      await tapVisible(tester, byKey('due-edit'));
      expect(figure('2,000'), findsNothing);
      await tapVisible(tester, byKey('due-amount-hidden'));
      expect(figure('2,000'), findsOneWidget);
    });
  });

  group('one due', () {
    testWidgets('says what is left, what was paid, when, and where it came from', (tester) async {
      final h = ContactsHarness();
      h.owed = [
        dueJson(
          'd9',
          kind: 'invoice',
          origin: 'invoice',
          amount: 200000,
          settled: 50000,
          status: 'partial',
          on: '2027-01-10',
          notes: 'على دفعتين',
        ),
      ];
      h.knowsDue('d9');
      await h.start(tester, (c) => openDue(c, 'd9'));
      expect(find.text(t('dues.origin_help')), findsOneWidget);
      expect(find.text(t('dues.you_get', params: {'name': 'منى السيد'})), findsOneWidget);
      await scrollTo(tester, find.text(t('dues.kind.invoice')));
      expect(find.text(t('dues.paid')), findsOneWidget);
      await scrollTo(tester, find.text('على دفعتين'));
      for (final key in ['due-edit', 'due-cancel', 'due-delete']) {
        expect(byKey(key), findsNothing);
      }
    });

    testWidgets('leads to the record it came from where a feature knows the way and the member may see it', (
      tester,
    ) async {
      for (final (permission, leads) in [('dues.view', true), ('nothing.view', false)]) {
        final h = ContactsHarness();
        h.owed = [dueJson('d9', kind: 'other', origin: 'fixture')];
        h.knowsDue('d9');
        final opened = <String>[];
        h.container.read(dueOriginsProvider.notifier).add('fixture', (
          labelKey: 'dues.kind.invoice',
          permission: permission,
          open: (_, id) => opened.add(id),
        ));
        await h.start(tester, (c) => openDue(c, 'd9'));
        final way = find.descendant(of: byKey('due-origin'), matching: find.byType(TextButton));
        expect(way, leads ? findsOneWidget : findsNothing);
        if (!leads) continue;
        await tester.tap(way);
        expect(opened, ['o1']);
        await tester.pumpWidget(const SizedBox());
      }
    });

    testWidgets('a loan names its own page where a feature knows the way, and is changed here all the same', (
      tester,
    ) async {
      for (final knows in [true, false]) {
        final h = ContactsHarness();
        h.owed = [dueJson('d9', kind: 'loan')];
        h.knowsDue('d9');
        final opened = <String>[];
        if (knows) {
          h.container.read(dueOriginsProvider.notifier).add('loan', (
            labelKey: 'dues.kind.loan',
            permission: 'dues.view',
            open: (_, id) => opened.add(id),
          ));
        }
        await h.start(tester, (c) => openDue(c, 'd9'));
        expect(find.text(t('dues.origin.loan')), knows ? findsOneWidget : findsNothing);
        expect(byKey('due-origin'), knows ? findsOneWidget : findsNothing);
        if (knows) {
          await tester.tap(find.descendant(of: byKey('due-origin'), matching: find.byType(TextButton)));
          expect(opened, ['d9']);
        }
        await scrollTo(tester, byKey('due-edit'));
        await tester.pumpWidget(const SizedBox());
      }
    });

    for (final (status, direction, sentence) in [
      ('settled', 'receivable', 'dues.you_got'),
      ('cancelled', 'receivable', 'dues.you_got'),
      ('settled', 'payable', 'dues.you_gave'),
      ('cancelled', 'payable', 'dues.you_gave'),
    ]) {
      testWidgets('$status, $direction: it is not owed any more, here and beside the contact', (tester) async {
        final h = ContactsHarness()
          ..knowsContact('mona')
          ..knowsDue('d9');
        h.owed = [dueJson('d9', direction: direction, settled: status == 'settled' ? 500000 : 0, status: status)];
        await h.start(tester, (c) => openContact(c, 'mona'));
        await tapVisible(tester, byKey('dues-all'));
        await scrollTo(tester, byKey('due-d9'));
        final row = find.descendant(of: byKey('due-d9'), matching: find.textContaining(t('dues.${direction}_past')));
        expect(row, findsOneWidget);
        await tapVisible(tester, byKey('due-d9'));
        expect(find.text(t(sentence, params: {'name': 'منى السيد'})), findsOneWidget);
        for (final present in ['dues.you_get', 'dues.you_give']) {
          expect(find.text(t(present, params: {'name': 'منى السيد'})), findsNothing);
        }
      });
    }

    testWidgets('is cancelled after a question, opened again, and deleted; the list behind follows', (tester) async {
      final h = ContactsHarness()..knowsDue('d1');
      await h.go(tester, 'dues');
      await tapVisible(tester, byKey('due-d1'));
      await tapVisible(tester, byKey('due-cancel'));
      expect(h.api.sent('PATCH /dues/d1'), isEmpty);
      await say(tester, 'dues.cancel_yes');
      expect(h.api.lastBody('PATCH /dues/d1'), {'is_cancelled': true});
      await scrollTo(tester, find.text(t('dues.cancelled')));
      await tapVisible(tester, byKey('due-reopen'));
      expect(h.api.lastBody('PATCH /dues/d1'), {'is_cancelled': false});
      // The message about it goes away.
      await tester.pumpAndSettle(const Duration(seconds: 5));
      await tapVisible(tester, byKey('due-delete'));
      await say(tester, 'dues.delete');
      expect(byKey('due-delete'), findsNothing);
      await scrollTo(tester, byKey('due-d2'));
      expect(byKey('due-d1'), findsNothing);
      // The total followed too.
      expect(h.api.sent('GET /dues'), hasLength(2));
      expect(figure('1,500'), findsWidgets);
    });

    testWidgets('a refusal because something was paid meanwhile is explained, and it loads again', (tester) async {
      final h = ContactsHarness()..knowsDue('d1');
      h.api.fails('PATCH /dues/d1', 409, 'due_has_payments');
      await h.start(tester, (c) => openDue(c, 'd1'));
      await tapVisible(tester, byKey('due-cancel'));
      await say(tester, 'dues.cancel_yes');
      expect(find.text(t('dues.error.has_payments')), findsOneWidget);
      expect(h.api.sent('GET /dues/d1'), hasLength(2));
    });

    testWidgets('a lost answer to a change says so and loads again', (tester) async {
      final h = ContactsHarness()..knowsDue('d1');
      h.api.on('DELETE /dues/d1', (_) => throw http.ClientException('lost'));
      await h.start(tester, (c) => openDue(c, 'd1'));
      await tapVisible(tester, byKey('due-delete'));
      await say(tester, 'dues.delete');
      expect(find.text(t('contacts.error.maybe_done')), findsOneWidget);
      expect(h.api.sent('GET /dues/d1'), hasLength(2));
    });

    testWidgets('deleting one that somebody else deleted first is done', (tester) async {
      final h = ContactsHarness()..knowsDue('d1');
      h.api.fails('DELETE /dues/d1', 404, 'not_found');
      await h.start(tester, (c) => openDue(c, 'd1'));
      await tapVisible(tester, byKey('due-delete'));
      await say(tester, 'dues.delete');
      expect(find.text(t('dues.deleted')), findsOneWidget);
    });

    for (final (status, code) in [(403, 'forbidden'), (404, 'not_found')]) {
      testWidgets('after a $status it does not come back while the API is out of reach', (tester) async {
        final h = ContactsHarness()..knowsDue('d1');
        await h.start(tester, (c) => openDue(c, 'd1'));
        expect(find.text('سلفة للسيارة'), findsOneWidget);
        h.api.fails('GET /dues/d1', status, code, message: '');
        h.container.read(contactsChangesProvider.notifier).reload();
        await tester.pumpAndSettle();
        expect(find.text('سلفة للسيارة'), findsNothing);
        h.api.on('GET /dues/d1', (_) => throw http.ClientException('lost'));
        h.container.read(contactsChangesProvider.notifier).reload();
        await tester.pumpAndSettle();
        expect(find.text('سلفة للسيارة'), findsNothing);
        expect(byKey('due-edit'), findsNothing);
      });
    }

    testWidgets('closes with its workspace, and is not asked for in the next', (tester) async {
      final h = ContactsHarness()..knowsDue('d1');
      await h.start(tester, (c) => openDue(c, 'd1'));
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(byKey('due-edit'), findsNothing);
      expect(h.api.sent('GET /dues/d1'), hasLength(1));
    });

    testWidgets('its files are shown, and never kept', (tester) async {
      final h = ContactsHarness();
      h.owed = [
        dueJson('d1', files: [fileJson('f1', 'العقد.pdf')]),
      ];
      h.knowsDue('d1');
      await h.start(tester, (c) => openDue(c, 'd1'));
      await scrollTo(tester, byKey('attachment-f1'));
      expect(h.kept, isNot(contains(linkSecret)));
    });
  });

  group('the form', () {
    /// Chooses a contact, and types what is needed.
    Future<void> complete(WidgetTester tester, {String amount = '1500.50'}) async {
      await tapVisible(tester, byKey('due-contact'));
      await tapVisible(tester, byKey('pick-contact-mona'));
      await fill(tester, 'due-title', 'سلفة');
      await fill(tester, 'due-amount', amount);
    }

    testWidgets('records a due with everything', (tester) async {
      final h = ContactsHarness()..takesDues();
      await h.go(tester, 'dues');
      await tapVisible(tester, byKey('dues-add'));
      expect(find.text(t('dues.receivable_help')), findsOneWidget);
      await tapVisible(tester, byKey('direction-payable').hitTestable());
      await complete(tester);
      await fill(tester, 'due-notes', 'نقدًا');
      await tapVisible(tester, byKey('due-save'));
      expect(h.api.lastBody('POST /dues'), {
        'contact_id': 'mona',
        'direction': 'payable',
        'title': 'سلفة',
        'amount': {'amount': 150050, 'currency': 'EGP'},
        'notes': 'نقدًا',
      });
      expect(find.text(t('dues.added')), findsOneWidget);
      await tapVisible(tester, byKey('direction-payable'));
      await scrollTo(tester, byKey('due-made1'));
    });

    testWidgets('says what is missing, and that zero is no amount', (tester) async {
      final h = ContactsHarness();
      await h.start(tester, addDue);
      await tapVisible(tester, byKey('due-save'));
      expect(find.text(t('dues.pick_contact')), findsOneWidget);
      await scrollTo(tester, byKey('due-amount'));
      expect(find.text(t('validation.required')), findsWidgets);
      await complete(tester, amount: '0');
      await tapVisible(tester, byKey('due-save'));
      await scrollTo(tester, find.text(t('dues.amount_positive')));
      expect(h.api.sent('POST /dues'), isEmpty);
    });

    testWidgets('another currency reads the same digits again', (tester) async {
      final h = ContactsHarness()..takesDues();
      await h.start(tester, addDue);
      await complete(tester, amount: '1500');
      await tapVisible(tester, byKey('amount-currency'));
      await tapVisible(tester, find.text('ين ياباني'));
      await tapVisible(tester, byKey('due-save'));
      expect(h.api.lastBody('POST /dues')['amount'], {'amount': 1500, 'currency': 'JPY'});
    });

    for (final (what, lost, sentence) in <(String, http.Response Function(), String)>[
      ('no connection', () => throw http.ClientException('lost'), 'dues.error.maybe_added'),
      ('a server error', () => FakeApi.error(500, 'server_error', 'Oops.'), 'dues.error.maybe_added_look'),
      (
        'an answer that cannot be read',
        () => http.Response('<html>', 200, headers: {'content-type': 'text/html'}),
        'dues.error.maybe_added_look',
      ),
      ('an answer without a due', () => FakeApi.jsonResponse({'data': null}, 201), 'dues.error.maybe_added_look'),
    ]) {
      testWidgets('after $what a second try has the same key and records it once', (tester) async {
        final h = ContactsHarness();
        await h.go(tester, 'dues');
        // The API recorded it; only the answer is lost.
        h.api.on('POST /dues', (request) {
          h.recordDue(request);
          return lost();
        });
        await tapVisible(tester, byKey('dues-add'));
        await complete(tester);
        await tapVisible(tester, byKey('due-save'));
        expect(find.text(t(sentence)), findsOneWidget);

        h.takesDues();
        await tapVisible(tester, byKey('due-save'));
        final keys = [for (final sent in h.api.sent('POST /dues')) sent.headers['Idempotency-Key']];
        expect(keys, hasLength(2));
        expect(keys.toSet(), hasLength(1));
        expect(h.owed.where((due) => '${due['id']}'.startsWith('made')), hasLength(1));
        await scrollTo(tester, byKey('due-made1'));
      });
    }

    testWidgets('whoever leaves after a lost answer finds the list as it is now', (tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'dues');
      h.api.on('POST /dues', (request) {
        h.recordDue(request);
        throw http.ClientException('lost');
      });
      await tapVisible(tester, byKey('dues-add'));
      await complete(tester);
      await tapVisible(tester, byKey('due-save'));
      await goBack(tester);
      await say(tester, 'leave.unsaved');
      await scrollTo(tester, byKey('due-made1'));
    });

    testWidgets('something else typed after a failure is another due with another key', (tester) async {
      final h = ContactsHarness();
      h.api.fails('POST /dues', 409, 'idempotency_in_progress');
      await h.start(tester, addDue);
      await complete(tester);
      await tapVisible(tester, byKey('due-save'));
      expect(find.text(t('dues.error.in_progress')), findsOneWidget);
      await fill(tester, 'due-title', 'سلفة أخرى');
      await tapVisible(tester, byKey('due-save'));
      expect({for (final sent in h.api.sent('POST /dues')) sent.headers['Idempotency-Key']}, hasLength(2));
    });

    testWidgets('files go up after it is saved, once; a file that fails never saves it again', (tester) async {
      final source = FakeAttachmentSource()..next = [phoneFile('عقد.pdf')];
      final h = ContactsHarness(source: source)..takesDues();
      h.api.fails('POST /attachments', 422, 'validation_failed');
      await h.start(tester, addDue);
      await complete(tester);
      await tapVisible(tester, byKey('attachment-add'));
      await tapVisible(tester, byKey('attachment-from-files'));
      await tapVisible(tester, byKey('due-save'));
      expect(h.api.sent('POST /attachments'), hasLength(1));
      // The problem with the file is on a sheet: whatever is done there, the due is saved.
      if (find.byType(BottomSheet).evaluate().isNotEmpty) {
        await tester.tapAt(const Offset(10, 10));
        await tester.pumpAndSettle();
      }
      expect(h.api.sent('POST /dues'), hasLength(1));
    });

    testWidgets('files are not offered while the app has no way to choose them', (tester) async {
      final h = ContactsHarness();
      await h.start(tester, addDue);
      await scrollTo(tester, byKey('due-shared'));
      expect(byKey('attachment-add'), findsNothing);
    });

    testWidgets('says who will see it, but not to somebody who is alone', (tester) async {
      final h = ContactsHarness(members: 1);
      await h.start(tester, addDue);
      await scrollTo(tester, byKey('due-notes'));
      expect(byKey('due-shared'), findsNothing);
    });

    testWidgets('changing sends only what is different, and clears the day', (tester) async {
      final h = ContactsHarness()..knowsDue('d1');
      await h.start(tester, (c) => openDue(c, 'd1'));
      await tapVisible(tester, byKey('due-edit'));
      await scrollTo(tester, byKey('due-day'));
      await tapVisible(tester, find.byTooltip(t('dues.day_clear')));
      await fill(tester, 'due-amount', '6000');
      await tapVisible(tester, byKey('due-save'));
      expect(h.api.lastBody('PATCH /dues/d1'), {
        'amount': {'amount': 600000, 'currency': 'EGP'},
        'due_on': null,
      });
    });

    testWidgets('after a payment the rest is fixed, and the amount not below what is paid', (tester) async {
      final h = ContactsHarness()..knowsDue('d2');
      await h.start(tester, (c) => openDue(c, 'd2'));
      await tapVisible(tester, byKey('due-edit'));
      expect(find.text(t('dues.fixed_help')), findsOneWidget);
      expect(byKey('direction-payable'), findsNothing);
      await scrollTo(tester, byKey('due-amount'));
      expect(byKey('amount-currency'), findsNothing);
      await fill(tester, 'due-amount', '499.99');
      await tapVisible(tester, byKey('due-save'));
      await scrollTo(tester, find.textContaining('أقل من المدفوع'));
      expect(h.api.sent('PATCH /dues/d2'), isEmpty);
    });

    testWidgets('a feature that holds more than the payments do says why the rest is fixed', (tester) async {
      final h = ContactsHarness()..knowsDue('d1');
      await h.start(tester, (c) => changeDue(c, Due.fromJson(h.owed.first), fixed: 'لأنها مسجلة'));
      expect(find.text('لأنها مسجلة'), findsOneWidget);
      expect(byKey('direction-payable'), findsNothing);
      expect(byKey('due-contact'), findsNothing);
      await fill(tester, 'due-title', 'للسيارة');
      await tapVisible(tester, byKey('due-save'));
      expect(h.api.lastBody('PATCH /dues/d1'), {'title': 'للسيارة'});
    });

    testWidgets('leaving asks first, also when an amount was only begun', (tester) async {
      final h = ContactsHarness();
      await h.start(tester, addDue);
      await fill(tester, 'due-amount', '-');
      await fill(tester, 'due-amount', '5');
      await goBack(tester);
      expect(find.text(t('leave.help')), findsOneWidget);
      await say(tester, 'leave.unsaved');
      expect(byKey('due-save'), findsNothing);
    });

    group('leaving while it is being saved', () {
      /// The question about leaving is open, and the save is not answered yet.
      Future<(ContactsHarness, Completer<http.Response>)> leaving(WidgetTester tester, {bool file = false}) async {
        final h = ContactsHarness(source: FakeAttachmentSource()..next = [phoneFile('عقد.pdf')]);
        final late = Completer<http.Response>();
        h.api.on('POST /dues', (_) => late.future);
        await h.start(tester, addDue);
        await complete(tester);
        if (file) {
          await tapVisible(tester, byKey('attachment-add'));
          await tapVisible(tester, byKey('attachment-from-files'));
        }
        await scrollTo(tester, byKey('due-save'));
        await tester.tap(byKey('due-save'));
        await tester.pump();
        await tester.tap(find.byType(BackButton).hitTestable());
        await tester.pump(const Duration(seconds: 1));
        expect(find.text(t('leave.help')), findsNothing, reason: 'it may well be recorded');
        expect(find.text(t(file ? 'dues.leave_saving_files' : 'leave.saving')), findsOneWidget);
        return (h, late);
      }

      Future<void> leave(WidgetTester tester) async {
        await say(tester, 'leave.go');
        expect(byKey('due-save'), findsNothing);
      }

      http.Response made() => FakeApi.jsonResponse({'data': dueJson('made1')}, 201);

      testWidgets('it is recorded before the answer: the form closes', (tester) async {
        final (_, late) = await leaving(tester);
        late.complete(made());
        await tester.pumpAndSettle();
        expect(find.byType(AlertDialog), findsNothing);
        expect(byKey('due-save'), findsNothing);
        expect(find.text(t('dues.added')), findsOneWidget);
      });

      testWidgets('it is recorded afterwards, and says so', (tester) async {
        final (_, late) = await leaving(tester);
        await leave(tester);
        late.complete(made());
        await tester.pumpAndSettle();
        expect(find.text(t('dues.added')), findsOneWidget);
      });

      testWidgets('its files stay behind, and it says so', (tester) async {
        final (h, late) = await leaving(tester, file: true);
        await leave(tester);
        late.complete(made());
        await tester.pumpAndSettle();
        expect(find.text(t('dues.added_no_files')), findsOneWidget);
        expect(h.api.sent('POST /attachments'), isEmpty);
      });

      testWidgets('its files go up when the question was not answered yet', (tester) async {
        final (h, late) = await leaving(tester, file: true);
        h.api.json('POST /attachments', {'data': fileJson('f1', 'عقد.pdf')}, status: 201);
        h.knowsDue('made1');
        late.complete(made());
        await tester.pumpAndSettle();
        expect(h.api.sent('POST /attachments'), hasLength(1));
        expect(byKey('due-save'), findsNothing);
      });

      for (final (reason, answer, sentence) in <(String, void Function(Completer<http.Response>), String)>[
        (
          'it is refused',
          (late) => late.complete(FakeApi.error(403, 'forbidden', '')),
          t('leave.not_saved', params: {'reason': t('error.forbidden')}),
        ),
        ('nobody knows', (late) => late.completeError(http.ClientException('lost')), t('dues.error.maybe_added_look')),
      ]) {
        testWidgets('$reason afterwards, and it says so', (tester) async {
          final (_, late) = await leaving(tester);
          await leave(tester);
          answer(late);
          await tester.pumpAndSettle();
          expect(find.text(sentence), findsOneWidget);
        });
      }
    });

    testWidgets('an untouched form closes without a question', (tester) async {
      final h = ContactsHarness()..knowsDue('d1');
      await h.start(tester, (c) => openDue(c, 'd1'));
      await tapVisible(tester, byKey('due-edit'));
      await goBack(tester);
      expect(find.text(t('leave.help')), findsNothing);
      expect(byKey('due-save'), findsNothing);
    });

    testWidgets('a switch of workspace while it is sent closes it and saves nothing in the next', (tester) async {
      final h = ContactsHarness();
      final late = Completer<http.Response>();
      h.api.on('POST /dues', (_) => late.future);
      await h.start(tester, addDue);
      await complete(tester);
      await scrollTo(tester, byKey('due-save'));
      await tester.tap(byKey('due-save'));
      await tester.pump();
      h.switchWorkspace('01WSSHOP');
      // The button was turning.
      await tester.pump();
      await tester.pumpAndSettle();
      late.complete(FakeApi.jsonResponse({'data': dueJson('late')}, 201));
      await tester.pumpAndSettle();
      expect(byKey('due-save'), findsNothing);
      expect(find.text(t('dues.added')), findsNothing);
      expect(h.api.sent('POST /dues').single.headers['X-Workspace-Id'], '01WSHOME');
    });

    testWidgets("the API's messages stand at their fields, also about a part of the amount", (tester) async {
      final h = ContactsHarness();
      h.api.fails(
        'POST /dues',
        422,
        'validation_failed',
        details: {
          'fields': {
            'amount.currency': ['عملة غير معروفة.'],
            'contact_id': ['جهة الاتصال في الأرشيف.'],
          },
        },
      );
      await h.start(tester, addDue);
      await complete(tester);
      await tapVisible(tester, byKey('due-save'));
      await scrollTo(tester, find.text('جهة الاتصال في الأرشيف.'));
      await scrollTo(tester, find.text('عملة غير معروفة.'));
      expect(byKey('form-error'), findsNothing);
    });

    testWidgets('from a contact it is filled in, and their balance follows', (tester) async {
      final h = ContactsHarness()
        ..knowsContact('omar')
        ..takesDues();
      await h.start(tester, (c) => openContact(c, 'omar'));
      await tapVisible(tester, byKey('contact-add-due'));
      expect(find.text('عمر'), findsWidgets);
      await fill(tester, 'due-title', 'سلفة');
      await fill(tester, 'due-amount', '100');
      await tapVisible(tester, byKey('due-save'));
      expect(h.api.lastBody('POST /dues'), containsPair('contact_id', 'omar'));
      expect(h.api.sent('GET /contacts/omar/balance'), hasLength(2));
      await scrollTo(tester, byKey('due-made1'));
    });
  });
}
