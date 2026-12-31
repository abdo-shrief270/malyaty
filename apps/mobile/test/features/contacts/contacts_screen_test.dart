import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

/// The name of each contact on the screen, from the top.
List<String> names(WidgetTester tester, List<String> known) {
  final found = known.where((name) => find.text(name).evaluate().isNotEmpty).toList();
  found.sort((a, b) => tester.getTopLeft(find.text(a)).dy.compareTo(tester.getTopLeft(find.text(b)).dy));
  return found;
}

const uri = '\u2066';

void main() {
  group('the list', () {
    for (final language in ['ar', 'en']) {
      testWidgets('says what is open with each contact in words, by currency ($language)', (tester) async {
        final h = ContactsHarness(language: language);
        await h.go(tester, 'contacts');
        await scrollTo(tester, byKey('contact-omar'));

        final arabic = language == 'ar';
        final line = find.descendant(
          of: byKey('contact-mona'),
          matching: find.textContaining(arabic ? 'لك ' : 'Owes you '),
        );
        final owes = tester.widget<Text>(line).data!;
        // One amount for each currency, never added up.
        expect(owes, contains('5,000'));
        expect(owes, contains('20'));
        expect(owes, contains('USD'));
        expect(find.textContaining('750.50'), findsOneWidget);
        expect(find.textContaining('12,000'), findsOneWidget);
        expect(
          find.descendant(of: byKey('contact-omar'), matching: find.textContaining(arabic ? 'عليك' : 'You owe')),
          findsNothing,
        );
        expect(h.api.sent('GET /contacts').single.url.queryParameters, {'limit': '50', 'filter[is_archived]': 'false'});
      });
    }

    testWidgets('searches in the API once the typing pauses, and an exact name comes first', (tester) async {
      final h = ContactsHarness();
      h.people = [contactJson('c1', 'عمر حسن'), contactJson('c2', 'سيد عمر'), contactJson('c3', 'عمر')];
      await h.go(tester, 'contacts');
      expect(names(tester, ['عمر حسن', 'سيد عمر']), ['عمر حسن', 'سيد عمر']);
      await type(tester, 'contacts-search', 'عم');
      await tester.pump(const Duration(milliseconds: 100));
      await type(tester, 'contacts-search', 'عمر');
      await tester.pump(const Duration(milliseconds: 400));
      await tester.pumpAndSettle();
      expect([for (final r in h.api.sent('GET /contacts')) r.url.queryParameters['filter[search]']], [null, 'عمر']);
      await scrollTo(tester, byKey('contact-c2'));
      expect(tester.getTopLeft(byKey('contact-c3')).dy, lessThan(tester.getTopLeft(byKey('contact-c1')).dy));
      await search(tester, 'contacts-search', 'لا أحد');
      expect(find.text(t('common.no_match')), findsOneWidget);
    });

    testWidgets('a late answer to an earlier search is not shown under the next', (tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'contacts');
      final late = Completer<http.Response>();
      h.api.on('GET /contacts', (request) {
        final asked = request.url.queryParameters['filter[search]'];
        if (asked == 'منى') return late.future;
        return FakeApi.jsonResponse(pageJson([contactJson('omar', 'عمر')]));
      });
      await type(tester, 'contacts-search', 'منى');
      await tester.pump(const Duration(milliseconds: 400));
      await search(tester, 'contacts-search', 'عمر');
      late.complete(FakeApi.jsonResponse(pageJson([contactJson('mona', 'منى السيد')])));
      await tester.pumpAndSettle();
      await scrollTo(tester, byKey('contact-omar'));
      expect(byKey('contact-mona'), findsNothing);
    });

    testWidgets('filters by role and archive', (tester) async {
      final h = ContactsHarness();
      h.people = [
        ...h.people,
        contactJson('old', 'مورّد قديم', roles: {'vendor'}, archived: true),
      ];
      await h.go(tester, 'contacts');
      await tapVisible(tester, byKey('contacts-only-vendor'));
      await scrollTo(tester, byKey('contact-nour'));
      expect(byKey('contact-mona'), findsNothing);
      await tapVisible(tester, byKey('contacts-archive'));
      expect(h.api.sent('GET /contacts').last.url.queryParameters, {
        'limit': '50',
        'filter[role]': 'vendor',
        'filter[is_archived]': 'true',
      });
      await scrollTo(tester, byKey('contact-old'));
      expect(byKey('contact-nour'), findsNothing);
      await tapVisible(tester, byKey('contacts-only-client'));
      expect(find.text(t('contacts.empty_role')), findsOneWidget);
    });

    testWidgets('loads more, and a page that failed can be asked for again', (tester) async {
      final h = ContactsHarness();
      var fails = true;
      h.api.on('GET /contacts', (request) {
        final cursor = request.url.queryParameters['cursor'];
        if (cursor == null) return FakeApi.jsonResponse(pageJson([contactJson('c1', 'أ')], next: 'two'));
        if (fails) return FakeApi.error(503, 'maintenance', 'Later.');
        return FakeApi.jsonResponse(pageJson([contactJson('c1', 'أ'), contactJson('c2', 'ب')]));
      });
      await h.go(tester, 'contacts');
      await tapVisible(tester, byKey('feed-more'));
      expect(byKey('form-error'), findsOneWidget);
      expect(byKey('contact-c1'), findsOneWidget);
      fails = false;
      await tapVisible(tester, byKey('feed-more'));
      await scrollTo(tester, byKey('contact-c2'));
      // One that moved between two pages stands there once.
      expect(byKey('contact-c1'), findsOneWidget);
      expect(byKey('feed-more'), findsNothing);
    });

    testWidgets('is empty, is refused, fails and is tried again', (tester) async {
      final h = ContactsHarness()..people = [];
      await h.go(tester, 'contacts');
      expect(find.text(t('contacts.empty')), findsOneWidget);
      expect(byKey('contacts-add'), findsOneWidget);
    });

    testWidgets('a refusal says so without "try again", and nothing stays on the phone', (tester) async {
      final h = ContactsHarness();
      h.prefs.values['cache.contacts.01USER.01WSHOME'] = '{"data":[{"id":"x","name":"قديم جدًا"}]}';
      h.api.fails('GET /contacts', 403, 'forbidden', message: '');
      await h.go(tester, 'contacts');
      expect(find.text(t('error.forbidden')), findsOneWidget);
      expect(find.text(t('common.try_again')), findsNothing);
      expect(byKey('contacts-add'), findsNothing);
      expect(h.kept, isNot(contains('قديم جدًا')));
    });

    testWidgets('an error without an earlier answer can be tried again', (tester) async {
      final h = ContactsHarness();
      h.api.fails('GET /contacts', 500, 'server_error');
      await h.go(tester, 'contacts');
      h.api.json('GET /contacts', pageJson(h.people));
      await tapVisible(tester, find.text(t('common.try_again')));
      await scrollTo(tester, byKey('contact-mona'));
    });

    testWidgets('a viewer sees them and nothing to change them with', (tester) async {
      final h = ContactsHarness(permissions: viewerRights)..knowsContact('mona');
      await h.go(tester, 'contacts');
      expect(byKey('contacts-add'), findsNothing);
      expect(find.text(t('contacts.read_only')), findsOneWidget);
      await tapVisible(tester, byKey('contact-mona'));
      await scrollTo(tester, byKey('due-d2'));
      for (final key in ['contact-add-due', 'contact-edit', 'contact-archive', 'contact-delete']) {
        expect(byKey(key), findsNothing);
      }
    });

    testWidgets('who may change only their own is told so', (tester) async {
      final h = ContactsHarness(permissions: const ['contacts.view', 'contacts.create', 'contacts.update']);
      await h.go(tester, 'contacts');
      expect(find.text(t('contacts.own_only')), findsOneWidget);
      // Nothing about money without `dues.view`, also not the eye that hides it.
      expect(find.byTooltip(t('privacy.hide')), findsNothing);
      expect(find.textContaining('5,000'), findsNothing);
    });

    testWidgets('hidden balances stay hidden', (tester) async {
      final h = ContactsHarness()..hideBalances();
      h.knowsContact('mona');
      await h.go(tester, 'contacts');
      await scrollTo(tester, byKey('contact-omar'));
      for (final figure in ['5,000', '750.50', '12,000']) {
        expect(find.textContaining(figure), findsNothing);
      }
      await tapVisible(tester, byKey('contact-mona'));
      expect(find.textContaining('5,000'), findsNothing);
      expect(find.textContaining('4,249'), findsNothing);
      await scrollTo(tester, byKey('due-d2'));
      expect(find.textContaining('1,500'), findsNothing);
    });
  });

  group('offline and other workspaces', () {
    testWidgets('the last list is shown and says so; no phone, email or note is kept', (tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'contacts');
      expect(h.prefs.values, contains('cache.contacts.01USER.01WSHOME'));
      for (final secret in [secretPhone, secretEmail, secretNote]) {
        expect(h.kept, isNot(contains(secret)));
      }

      final later = ContactsHarness()..prefs.values.addAll(h.prefs.values);
      later.api.fails('GET /contacts', 500, 'server_error');
      await later.go(tester, 'contacts');
      expect(find.text(t('home.offline')), findsOneWidget);
      await scrollTo(tester, byKey('contact-mona'));
    });

    testWidgets('a search is not kept', (tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'contacts');
      final before = h.kept;
      await search(tester, 'contacts-search', 'منى');
      expect(h.kept, before);
    });

    testWidgets('a reload that fails keeps the newer list, not the one on the phone', (tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'contacts');
      h.takesContacts();
      await tapVisible(tester, byKey('contacts-add'));
      h.api.fails('GET /contacts', 500, 'server_error');
      await fill(tester, 'contact-name', 'ليلى');
      await tapVisible(tester, byKey('contact-save'));
      expect(find.text(t('home.offline')), findsOneWidget);
      await scrollTo(tester, byKey('contact-new1'));
    });

    testWidgets('another workspace never shows this one, also not when its answer is late', (tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'contacts');
      final late = Completer<http.Response>();
      h.api.on(
        'GET /contacts',
        (request) => request.headers['X-Workspace-Id'] == '01WSHOME'
            ? late.future
            : FakeApi.jsonResponse(pageJson([contactJson('shop', 'زبون المحل')])),
      );
      await tester.fling(find.byType(ListView).hitTestable().last, const Offset(0, 400), 1000);
      await tester.pump(const Duration(seconds: 1));
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      late.complete(FakeApi.jsonResponse(pageJson(h.people)));
      await tester.pumpAndSettle();
      await tester.tap(byKey('nav-contacts'));
      await tester.pumpAndSettle();
      await scrollTo(tester, byKey('contact-shop'));
      expect(byKey('contact-mona'), findsNothing);
      expect(h.prefs.values['cache.contacts.01USER.01WSSHOP'], isNot(contains('منى')));
    });

    testWidgets('an open contact and an open form close with their workspace', (tester) async {
      final h = ContactsHarness()..knowsContact('mona');
      await h.go(tester, 'contacts');
      await tapVisible(tester, byKey('contact-mona'));
      await tapVisible(tester, byKey('contact-edit'));
      await fill(tester, 'contact-name', 'منى المصري');
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(byKey('contact-save'), findsNothing);
      expect(find.text('منى السيد'), findsNothing);
      expect(h.api.sent('PATCH /contacts/mona'), isEmpty);
      expect(
        h.api.requests.where((r) => r.headers['X-Workspace-Id'] == '01WSSHOP' && '${r.url}'.contains('mona')),
        isEmpty,
      );
    });
  });

  group('one contact', () {
    testWidgets('shows the balance in words, what it comes to, and names what is missing from it', (tester) async {
      final h = ContactsHarness(language: 'en');
      h.knowsContact(
        'mona',
        inBase: inBaseJson(
          'mona',
          balanceJson(receivable: [money(500000), money(2000, 'USD')], payable: [money(9000, 'IRR')]),
          receivable: 100000,
          payable: 175000,
          converted: true,
          unconverted: ['IRR'],
        ),
      );
      await h.start(tester, (c) => openContact(c, 'mona'));
      expect(find.text(t('balance.receivable', language: 'en')), findsOneWidget);
      // More is owed to them: the words say it, not a minus.
      expect(find.text(t('balance.net_payable', language: 'en')), findsOneWidget);
      expect(find.textContaining('750', findRichText: true), findsOneWidget);
      expect(find.textContaining('-', findRichText: true), findsNothing);
      expect(find.text('≈'), findsOneWidget);
      expect(find.text(t('balance.unconverted', language: 'en', params: {'currencies': 'IRR'})), findsOneWidget);
    });

    testWidgets('without the right to see dues it neither shows nor asks for anything about money', (tester) async {
      final h = ContactsHarness(permissions: const [...contactRights, 'dues.create'])..knowsContact('mona');
      await h.start(tester, (c) => openContact(c, 'mona'));
      await scrollTo(tester, byKey('contact-delete'));
      expect(find.text(t('balance.title')), findsNothing);
      expect(find.text(t('nav.dues')), findsNothing);
      expect(byKey('contact-add-due'), findsNothing);
      expect(h.api.sent('GET /contacts/mona/balance'), isEmpty);
      expect(h.api.sent('GET /dues'), isEmpty);
      // Nor for the members.
      expect(h.api.sent('GET /members'), isEmpty);
    });

    testWidgets('the phone and the email are copied', (tester) async {
      final copied = <String>[];
      tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(SystemChannels.platform, (call) async {
        if (call.method == 'Clipboard.setData') copied.add((call.arguments as Map)['text'] as String);
        return null;
      });
      addTearDown(() => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(SystemChannels.platform, null));
      final h = ContactsHarness()..knowsContact('mona');
      await h.start(tester, (c) => openContact(c, 'mona'));
      expect(find.textContaining(uri), findsWidgets);
      await tapVisible(tester, byKey('contact-phone'));
      expect(find.text(t('common.copied')), findsOneWidget);
      await tapVisible(tester, byKey('contact-email'));
      expect(copied, [secretPhone, secretEmail]);
    });

    testWidgets('a linked member is named', (tester) async {
      final h = ContactsHarness();
      h.people = [contactJson('mona', 'منى', linked: 'Um2')];
      h.knowsContact('mona');
      await h.start(tester, (c) => openContact(c, 'mona'));
      await scrollTo(tester, find.text('Kholoud Mostafa'));
      expect(h.api.sent('GET /members').single.url.queryParameters['filter[status]'], 'active');
    });

    testWidgets('its dues are by day, name what they are for, and can show the paid ones', (tester) async {
      final h = ContactsHarness()..knowsContact('mona');
      await h.start(tester, (c) => openContact(c, 'mona'));
      await scrollTo(tester, byKey('due-d2'));
      expect(byKey('due-d3'), findsNothing);
      expect(find.text('تصميم شعار'), findsOneWidget);
      expect(h.api.sent('GET /dues').single.url.queryParameters, {
        'limit': '50',
        'sort': 'due_on',
        'filter[contact_id]': 'mona',
        'filter[status]': 'open,partial',
      });
      await tapVisible(tester, byKey('dues-settled'));
      expect(find.text(t('dues.empty_filter')), findsOneWidget);
    });

    testWidgets('goes to the archive and comes back, and the list behind follows', (tester) async {
      final h = ContactsHarness()..knowsContact('mona');
      await h.go(tester, 'contacts');
      await tapVisible(tester, byKey('contact-mona'));
      await tapVisible(tester, byKey('contact-archive'));
      expect(h.api.lastBody('PATCH /contacts/mona'), {'is_archived': true});
      expect(find.text(t('contacts.archived_done', params: {'name': 'منى السيد'})), findsOneWidget);
      await scrollTo(tester, find.text(t('contacts.archived_notice')));
      // Nothing new is recorded with somebody in the archive.
      expect(byKey('contact-add-due'), findsNothing);
      await goBack(tester);
      expect(byKey('contact-mona'), findsNothing);
      await tapVisible(tester, byKey('contacts-archive'));
      await tapVisible(tester, byKey('contact-mona'));
      // The message about the archive is over the end of the page until it goes by itself.
      expect(find.byType(SnackBar), findsOneWidget);
      await tester.pump(const Duration(seconds: 10));
      await tester.pumpAndSettle();
      expect(find.byType(SnackBar), findsNothing);
      await tapVisible(tester, byKey('contact-restore'));
      expect(h.api.lastBody('PATCH /contacts/mona'), {'is_archived': false});
    });

    testWidgets('is deleted after a question', (tester) async {
      final h = ContactsHarness()..knowsContact('omar');
      await h.go(tester, 'contacts');
      await tapVisible(tester, byKey('contact-omar'));
      await tapVisible(tester, byKey('contact-delete'));
      expect(h.api.sent('DELETE /contacts/omar'), isEmpty);
      await tester.tap(find.text(t('contacts.delete')).last);
      await tester.pumpAndSettle();
      expect(find.text(t('contacts.deleted', params: {'name': 'عمر'})), findsOneWidget);
      expect(byKey('contact-delete'), findsNothing);
      await scrollTo(tester, byKey('contact-nour'));
      expect(byKey('contact-omar'), findsNothing);
    });

    testWidgets('one in use is offered the archive instead', (tester) async {
      final h = ContactsHarness()..knowsContact('mona');
      h.api.fails('DELETE /contacts/mona', 409, 'contact_in_use');
      await h.start(tester, (c) => openContact(c, 'mona'));
      await tapVisible(tester, byKey('contact-delete'));
      await tester.tap(find.text(t('contacts.delete')).last);
      await tester.pumpAndSettle();
      expect(find.text(t('contacts.in_use_archive')), findsOneWidget);
      await tester.tap(find.text(t('contacts.archive')).last);
      await tester.pumpAndSettle();
      expect(h.api.lastBody('PATCH /contacts/mona'), {'is_archived': true});
    });

    testWidgets('one in use that is in the archive already gets the sentence', (tester) async {
      final h = ContactsHarness();
      h.people = [contactJson('mona', 'منى', archived: true)];
      h
        ..knowsContact('mona')
        ..api.fails('DELETE /contacts/mona', 409, 'contact_in_use');
      await h.start(tester, (c) => openContact(c, 'mona'));
      await tapVisible(tester, byKey('contact-delete'));
      await tester.tap(find.text(t('contacts.delete')).last);
      await tester.pumpAndSettle();
      expect(find.text(t('contacts.error.in_use')), findsOneWidget);
    });

    testWidgets('a lost answer to a delete reloads everything and says it may be done', (tester) async {
      final h = ContactsHarness()..knowsContact('mona');
      await h.go(tester, 'contacts');
      await tapVisible(tester, byKey('contact-mona'));
      h.api.on('DELETE /contacts/mona', (_) => throw http.ClientException('lost'));
      final before = h.api.sent('GET /contacts').length;
      await tapVisible(tester, byKey('contact-delete'));
      await tester.tap(find.text(t('contacts.delete')).last);
      await tester.pumpAndSettle();
      expect(find.text(t('contacts.error.maybe_done')), findsOneWidget);
      expect(h.api.sent('GET /contacts/mona'), hasLength(2));
      await goBack(tester);
      expect(h.api.sent('GET /contacts').length, greaterThan(before));
    });

    testWidgets('one that is gone says so, and the list behind is asked for again', (tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'contacts');
      h.people = [...h.people.where((p) => p['id'] != 'mona')];
      h.api.fails('GET /contacts/mona', 404, 'not_found', message: '');
      await tapVisible(tester, byKey('contact-mona'));
      expect(find.text(t('error.not_found')), findsOneWidget);
      expect(find.text(t('common.try_again')), findsNothing);
      await goBack(tester);
      expect(byKey('contact-mona'), findsNothing);
    });
  });
}
