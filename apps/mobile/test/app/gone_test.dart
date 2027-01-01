import 'dart:async';

import 'package:flutter/widgets.dart' show BuildContext;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/contacts/domain/contact.dart' show ContactQuery;
import 'package:malyaty/features/contacts/domain/due.dart' show DueQuery, DueState;
import 'package:malyaty/features/contacts/presentation/contacts_providers.dart';
import 'package:malyaty/features/projects/domain/project.dart' show ProjectQuery, ProjectShow;
import 'package:malyaty/features/projects/presentation/projects_providers.dart';
import 'package:malyaty/features/projects/projects_feature.dart' show openProject;
import 'package:malyaty/features/transactions/presentation/transactions_providers.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';

import '../features/contacts/support.dart' as contacts;
import '../features/projects/support.dart';

/// Somebody else deleted the record a screen shows. The lists are told, also when one of them loads again in the very same
/// frame for another reason: Riverpod throws "Tried to rebuild ... multiple times" when that happens while it notifies.
void main() {
  const ContactQuery people = (search: '', role: null, archived: false);
  const ProjectQuery projects = (show: ProjectShow.active, contactId: null, search: '');
  const DueQuery dues = (
    contactId: null,
    direction: DueDirection.receivable,
    state: DueState.owed,
    kind: null,
    from: null,
    to: null,
  );
  const entries = TransactionQuery();

  Future<void> check(
    WidgetTester tester,
    Future<void> Function(Future<void> Function(BuildContext context) open) start,
    FakeApi api, {
    required Future<void> Function(BuildContext context) open,
    required String route,
    required String list,
    required void Function() showList,
    required void Function() again,
    required void Function() listAgain,
  }) async {
    await start(open);
    showList();
    await tester.pumpAndSettle();
    final answer = Completer<http.Response>();
    api.on(route, (_) => answer.future);
    again();
    await tester.pump();
    listAgain();
    final asked = api.sent(list).length;
    answer.complete(FakeApi.error(404, 'not_found', 'Not found.'));
    await tester.idle();
    expect(tester.takeException(), isNull);
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
    // For its own reason, and then without the record.
    expect(api.sent(list).length, asked + 2);
  }

  testWidgets('a transaction', (tester) async {
    final h = EntriesHarness();
    await check(
      tester,
      (open) => h.start(tester, open),
      h.api,
      open: (context) => openTransaction(context, 'e1'),
      route: 'GET /transactions/e1',
      list: 'GET /transactions',
      showList: () => h.container.listen(transactionFeedProvider(entries), (_, _) {}),
      again: () => h.container.invalidate(transactionLoaderProvider('e1')),
      listAgain: () => h.container.invalidate(transactionFeedLoaderProvider(entries)),
    );
  });

  testWidgets('a project', (tester) async {
    final h = WorkHarness();
    await check(
      tester,
      (open) => h.start(tester, open),
      h.api,
      open: (context) => openProject(context, 'shop'),
      route: 'GET /projects/shop',
      list: 'GET /projects',
      showList: () => h.container.listen(projectFeedProvider(projects), (_, _) {}),
      again: () => h.container.invalidate(projectLoaderProvider('shop')),
      listAgain: () => h.container.invalidate(projectFeedLoaderProvider(projects)),
    );
  });

  testWidgets('a contact', (tester) async {
    final h = contacts.ContactsHarness();
    await check(
      tester,
      (open) => h.start(tester, open),
      h.api,
      open: (context) => openContact(context, 'mona'),
      route: 'GET /contacts/mona',
      list: 'GET /contacts',
      showList: () => h.container.listen(contactFeedProvider(people), (_, _) {}),
      again: () => h.container.invalidate(contactLoaderProvider('mona')),
      listAgain: () => h.container.invalidate(contactFeedLoaderProvider(people)),
    );
  });

  testWidgets('an amount that is owed', (tester) async {
    final h = contacts.ContactsHarness();
    await check(
      tester,
      (open) => h.start(tester, open),
      h.api,
      open: (context) => openDue(context, 'd1'),
      route: 'GET /dues/d1',
      list: 'GET /dues',
      showList: () => h.container.listen(dueFeedProvider(dues), (_, _) {}),
      again: () => h.container.invalidate(dueLoaderProvider('d1')),
      listAgain: () => h.container.invalidate(dueFeedLoaderProvider(dues)),
    );
  });
}
