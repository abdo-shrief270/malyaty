import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/contacts/presentation/contact_form_screen.dart' show addContact;
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  group('a new contact', () {
    testWidgets('is a person at home, takes everything, and stands in the list', (tester) async {
      final h = ContactsHarness()..takesContacts();
      await h.go(tester, 'contacts');
      await tapVisible(tester, byKey('contacts-add'));
      await fill(tester, 'contact-name', '  ليلى حسن ');
      await tapVisible(tester, byKey('contact-role-client'));
      await fill(tester, 'contact-phone', '٠١٠٠ ٥٥٥');
      await fill(tester, 'contact-email', 'layla@example.com');
      await fill(tester, 'contact-notes', 'صديقة');
      await tapVisible(tester, byKey('contact-member'));
      await tapVisible(tester, byKey('member-Um2'));
      await tapVisible(tester, byKey('contact-save'));
      expect(h.api.lastBody('POST /contacts'), {
        'name': 'ليلى حسن',
        'phone': '٠١٠٠ ٥٥٥',
        'email': 'layla@example.com',
        'notes': 'صديقة',
        'is_client': true,
        'is_vendor': false,
        'is_employee': false,
        'is_person': true,
        'linked_user_id': 'Um2',
      });
      expect(find.text(t('contacts.added', params: {'name': 'ليلى حسن'})), findsOneWidget);
      await scrollTo(tester, byKey('contact-new1'));
    });

    testWidgets('in a company nobody is guessed, and what is missing is said before anything is sent', (tester) async {
      final h = ContactsHarness(type: 'business');
      await h.start(tester, addContact);
      await tapVisible(tester, byKey('contact-save'));
      expect(find.text(t('validation.required')), findsOneWidget);
      await scrollTo(tester, find.text(t('contacts.pick_role')));
      expect(h.api.sent('POST /contacts'), isEmpty);
    });

    testWidgets('the API\'s messages stand at their fields', (tester) async {
      final h = ContactsHarness();
      h.api.fails(
        'POST /contacts',
        422,
        'validation_failed',
        details: {
          'fields': {
            'phone': ['رقم غير صحيح.'],
            'linked_user_id': ['مرتبط بجهة أخرى.'],
          },
        },
      );
      await h.start(tester, (c) => addContact(c, name: 'ليلى'));
      await tapVisible(tester, byKey('contact-save'));
      await scrollTo(tester, find.text('رقم غير صحيح.'));
      expect(byKey('form-error'), findsNothing);
      await scrollTo(tester, find.text('مرتبط بجهة أخرى.'));
    });

    for (final (what, answer) in <(String, http.Response Function())>[
      ('no connection', () => throw http.ClientException('lost')),
      ('a server error', () => FakeApi.error(500, 'server_error', 'Oops.')),
      ('an answer that cannot be read', () => http.Response('<html>', 200, headers: {'content-type': 'text/html'})),
      ('an answer without a contact', () => FakeApi.jsonResponse({'data': null}, 201)),
    ]) {
      testWidgets('after $what it says it may have been added, and the list is asked for again', (tester) async {
        final h = ContactsHarness();
        await h.go(tester, 'contacts');
        await tapVisible(tester, byKey('contacts-add'));
        await fill(tester, 'contact-name', 'ليلى');
        h.api.on('POST /contacts', (_) => answer());
        final before = h.api.sent('GET /contacts').length;
        await tapVisible(tester, byKey('contact-save'));
        expect(find.text(t('contacts.error.maybe_added')), findsOneWidget);
        // What was typed is still there.
        await scrollTo(tester, find.text('ليلى'));
        await goBack(tester);
        await tester.tap(find.text(t('leave.unsaved')));
        await tester.pumpAndSettle();
        expect(h.api.sent('GET /contacts').length, before + 1);
      });
    }

    testWidgets('leaving asks first once something is typed', (tester) async {
      final h = ContactsHarness();
      await h.start(tester, addContact);
      await goBack(tester);
      expect(byKey('contact-save'), findsNothing);

      final context = tester.element(find.byType(Scaffold).first);
      addContact(context).ignore();
      await tester.pumpAndSettle();
      await fill(tester, 'contact-name', 'ليلى');
      await goBack(tester);
      expect(find.text(t('leave.help')), findsOneWidget);
      await tester.tap(find.text(t('leave.stay')));
      await tester.pumpAndSettle();
      expect(find.text('ليلى'), findsOneWidget);
      await goBack(tester);
      await tester.tap(find.text(t('leave.unsaved')));
      await tester.pumpAndSettle();
      expect(byKey('contact-save'), findsNothing);
    });
  });

  group('leaving while a new contact is being saved', () {
    /// The question about leaving is open, and the save is not answered yet.
    Future<(ContactsHarness, Completer<http.Response>)> leaving(WidgetTester tester) async {
      final h = ContactsHarness();
      await h.go(tester, 'contacts');
      await tapVisible(tester, byKey('contacts-add'));
      await fill(tester, 'contact-name', 'ليلى');
      final late = Completer<http.Response>();
      h.api.on('POST /contacts', (_) => late.future);
      await scrollTo(tester, byKey('contact-save'));
      await tester.tap(byKey('contact-save'));
      await tester.pump();
      await tester.tap(find.byType(BackButton).hitTestable());
      await tester.pump(const Duration(seconds: 1));
      expect(find.text(t('leave.saving')), findsOneWidget);
      expect(find.text(t('leave.help')), findsNothing, reason: 'it may well be saved');
      return (h, late);
    }

    Future<void> leave(WidgetTester tester) async {
      await tester.tap(find.text(t('leave.go')));
      await tester.pumpAndSettle();
      expect(byKey('contact-save'), findsNothing);
    }

    http.Response made() => FakeApi.jsonResponse({'data': contactJson('new1', 'ليلى')}, 201);

    testWidgets('it is saved before the answer: the form closes', (tester) async {
      final (_, late) = await leaving(tester);
      late.complete(made());
      await tester.pumpAndSettle();
      expect(find.byType(AlertDialog), findsNothing);
      expect(byKey('contact-save'), findsNothing);
      expect(find.text(t('contacts.added', params: {'name': 'ليلى'})), findsOneWidget);
    });

    testWidgets('it is saved afterwards, and says so', (tester) async {
      final (_, late) = await leaving(tester);
      await leave(tester);
      late.complete(made());
      await tester.pumpAndSettle();
      expect(find.text(t('contacts.added', params: {'name': 'ليلى'})), findsOneWidget);
      expect(byKey('contacts-add'), findsOneWidget, reason: 'nothing else closed');
    });

    testWidgets('it fails afterwards, and says why', (tester) async {
      final (_, late) = await leaving(tester);
      await leave(tester);
      late.complete(FakeApi.error(403, 'forbidden', ''));
      await tester.pumpAndSettle();
      expect(find.text(t('leave.not_saved', params: {'reason': t('error.forbidden')})), findsOneWidget);
    });

    testWidgets('nobody knows afterwards, and it says so', (tester) async {
      final (_, late) = await leaving(tester);
      await leave(tester);
      late.completeError(http.ClientException('lost'));
      await tester.pumpAndSettle();
      expect(find.text(t('contacts.error.maybe_added')), findsOneWidget);
    });
  });

  group('changing a contact', () {
    testWidgets('sends only what is different, and an emptied field as null', (tester) async {
      final h = ContactsHarness()..knowsContact('mona');
      await h.start(tester, (c) => openContact(c, 'mona'));
      await tapVisible(tester, byKey('contact-edit'));
      await fill(tester, 'contact-notes', '');
      await tapVisible(tester, byKey('contact-role-client'));
      await tapVisible(tester, byKey('contact-save'));
      expect(h.api.lastBody('PATCH /contacts/mona'), {'notes': null, 'is_client': false});
      await scrollTo(tester, byKey('contact-phone'));
      expect(find.text(secretNote), findsNothing);
    });

    testWidgets('nothing different sends nothing', (tester) async {
      final h = ContactsHarness()..knowsContact('mona');
      await h.start(tester, (c) => openContact(c, 'mona'));
      await tapVisible(tester, byKey('contact-edit'));
      await tapVisible(tester, byKey('contact-save'));
      expect(byKey('contact-save'), findsNothing);
      expect(h.api.sent('PATCH /contacts/mona'), isEmpty);
    });

    testWidgets('without the right to see members the link is not offered', (tester) async {
      final h = ContactsHarness(permissions: contactRights);
      await h.start(tester, addContact);
      await scrollTo(tester, byKey('contact-notes'));
      expect(byKey('contact-member'), findsNothing);
      expect(h.api.sent('GET /members'), isEmpty);
    });
  });

  group('the picker', () {
    Future<(ContactsHarness, List<ContactPick?>)> open(
      WidgetTester tester, {
      ContactSummary? current,
      ContactRole? role,
      bool allowNone = false,
      List<String> permissions = allRights,
    }) async {
      final h = ContactsHarness(permissions: permissions);
      final picked = <ContactPick?>[];
      await h.start<ContactPick?>(
        tester,
        (c) => pickContact(c, current: current, role: role, allowNone: allowNone),
        onResult: picked.add,
      );
      return (h, picked);
    }

    testWidgets('gives the contact that was tapped', (tester) async {
      final (_, picked) = await open(tester);
      expect(byKey('pick-contact-none'), findsNothing);
      await tapVisible(tester, byKey('pick-contact-nour'));
      expect(picked.single!.contact!.id, 'nour');
    });

    testWidgets('asks the API with the role and the search, never for the archive', (tester) async {
      final (h, _) = await open(tester, role: ContactRole.vendor);
      await search(tester, 'contact-picker-search', 'النور');
      expect(h.api.sent('GET /contacts').last.url.queryParameters, {
        'limit': '50',
        'filter[search]': 'النور',
        'filter[role]': 'vendor',
        'filter[is_archived]': 'false',
      });
      expect(byKey('pick-contact-nour'), findsOneWidget);
    });

    testWidgets('a late answer to an earlier search is dropped', (tester) async {
      final (h, _) = await open(tester);
      final late = Completer<http.Response>();
      h.api.on(
        'GET /contacts',
        (request) => request.url.queryParameters['filter[search]'] == 'منى'
            ? late.future
            : FakeApi.jsonResponse(pageJson([contactJson('omar', 'عمر')])),
      );
      await type(tester, 'contact-picker-search', 'منى');
      await tester.pump(const Duration(milliseconds: 400));
      await search(tester, 'contact-picker-search', 'عمر');
      late.complete(FakeApi.jsonResponse(pageJson(h.people)));
      await tester.pumpAndSettle();
      expect(byKey('pick-contact-omar'), findsOneWidget);
      expect(byKey('pick-contact-mona'), findsNothing);
    });

    testWidgets('an exact name comes first', (tester) async {
      final h = ContactsHarness()..people = [contactJson('a', 'عمر حسن'), contactJson('b', 'عمر')];
      await h.start(tester, pickContact);
      await search(tester, 'contact-picker-search', 'عمر');
      expect(tester.getTopLeft(byKey('pick-contact-b')).dy, lessThan(tester.getTopLeft(byKey('pick-contact-a')).dy));
    });

    testWidgets('keeps the one the record has, also from the archive, and can give nobody', (tester) async {
      final (_, picked) = await open(
        tester,
        current: const ContactSummary(id: 'old', name: 'عميل قديم'),
        allowNone: true,
      );
      expect(byKey('pick-contact-old'), findsOneWidget);
      expect(find.bySemanticsLabel(RegExp(t('common.selected'))), findsWidgets);
      await tapVisible(tester, byKey('pick-contact-none'));
      expect(picked.single, (contact: null));
    });

    testWidgets('adds somebody on the spot with the name that was typed, and picks them', (tester) async {
      final (h, picked) = await open(tester, role: ContactRole.client);
      h.takesContacts();
      await search(tester, 'contact-picker-search', 'ليلى');
      expect(find.text(t('contacts.add_named', params: {'name': 'ليلى'})), findsOneWidget);
      await tester.tap(byKey('contact-picker-add'));
      await tester.pumpAndSettle();
      await tapVisible(tester, byKey('contact-save'));
      expect(h.api.lastBody('POST /contacts'), containsPair('is_client', true));
      expect(picked.single!.contact!.name, 'ليلى');
    });

    testWidgets('who may not add is not offered it, and a refusal is said', (tester) async {
      final h = ContactsHarness(permissions: viewerRights)..people = [];
      await h.start(tester, pickContact);
      expect(byKey('contact-picker-add'), findsNothing);
      expect(find.text(t('contacts.empty')), findsOneWidget);
    });

    testWidgets('closes with its workspace and gives nothing', (tester) async {
      final (h, picked) = await open(tester);
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(byKey('contact-picker-search'), findsNothing);
      expect(picked, [null]);
    });
  });
}
