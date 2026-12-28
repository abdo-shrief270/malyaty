import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/core/money/money.dart';
import 'package:malyaty/core/money/money_formatter.dart';
import 'package:malyaty/features/contacts/domain/contact.dart';
import 'package:malyaty/features/contacts/domain/due.dart';
import 'package:malyaty/features/contacts/l10n/strings_en.dart';
import 'package:malyaty/features/contacts/presentation/parts.dart';
import 'package:material_ui/material_ui.dart' show Locale;

import 'support.dart';

DueQuery query({
  String? contact,
  DueDirection? direction,
  DueState state = DueState.owed,
  DueKind? kind,
  String? from,
  String? to,
}) => (contactId: contact, direction: direction, state: state, kind: kind, from: from, to: to);

void main() {
  test('what is kept of a contact and a due has no phone, email, note, file or link', () {
    final contact = Contact.forPhone(contactJson('c1', 'منى'));
    expect(contact.keys, {
      'id',
      'name',
      'is_client',
      'is_vendor',
      'is_employee',
      'is_person',
      'is_archived',
      'balance',
    });
    final due = Due.forPhone(dueJson('d1', notes: secretNote, files: [fileJson('f1', 'عقد.pdf')]));
    expect('$due', isNot(contains(secretNote)));
    expect('$due', isNot(contains(linkSecret)));
    // What the list shows is all there.
    expect(Due.fromJson(due).title, 'سلفة للسيارة');
    expect(Due.fromJson(due).contact.name, 'منى السيد');
  });

  test('what stays owed counts what waits as owed, and says how much that is', () {
    ({int owed, int waiting}) of(Due due, {int? adding, bool waits = false}) {
      final stays = staysOwed(due, adding: adding == null ? null : Money(adding, 'EGP'), waits: waits);
      return (owed: stays.owed.amount, waiting: stays.waiting.amount);
    }

    final due = Due.fromJson(dueJson('d1', amount: 45050, waiting: 10000));
    expect(of(due), (owed: 45050, waiting: 10000));
    expect(of(due, adding: 20000), (owed: 25050, waiting: 10000));
    expect(of(due, adding: 35050), (owed: 10000, waiting: 10000));
    expect(of(due, adding: 20000, waits: true), (owed: 45050, waiting: 30000));
    expect(of(due, adding: 35050, waits: true), (owed: 45050, waiting: 45050));
    final plain = Due.fromJson(dueJson('d1', amount: 45050));
    expect(of(plain, adding: 45050), (owed: 0, waiting: 0));
    expect(of(plain, adding: 45050, waits: true), (owed: 45050, waiting: 45050));
    expect(of(Due.fromJson(dueJson('d1', status: 'settled', settled: 500000))), (owed: 0, waiting: 0));
  });

  test('and it is one sentence for every place', () {
    const formatter = MoneyFormatter(languageCode: 'en', hidden: false);
    const strings = AppStrings(Locale('en'), {'en': contactsEn});
    String of(Due due, {int? adding, bool waits = false}) =>
        staysOwedSentence(strings, formatter, due, adding: adding == null ? null : Money(adding, 'EGP'), waits: waits);
    final due = Due.fromJson(dueJson('d1', amount: 45050, waiting: 10000));
    expect(of(due, adding: 20000), 'EGP 250.50 stays owed after this. EGP 100 of it is waiting to be counted.');
    expect(of(due, adding: 35050), 'EGP 100 stays owed after this. All of it is waiting to be counted.');
    expect(
      of(due, adding: 35050, waits: true),
      'EGP 450.50 stays owed after this. All of it is waiting to be counted.',
    );
    final plain = Due.fromJson(dueJson('d1', amount: 45050));
    expect(of(plain, adding: 45050), 'Nothing stays owed after this.');
    expect(of(plain, adding: 45050, waits: true), isNot(contains('Nothing')));
    expect(of(due), 'EGP 450.50 is still owed. EGP 100 of it is waiting to be counted.');
    expect(of(Due.fromJson(dueJson('d1', status: 'settled', settled: 500000))), 'Nothing is owed any more.');
  });

  test('a whole name that was searched for comes first, letters written one for another included', () {
    final found = [
      for (final name in ['أحمد سمير', 'سمير أحمد', 'احمد', 'محمد أحمد']) ContactSummary(id: name, name: name),
    ];
    expect(exactFirst(found, 'أحمد ').map((c) => c.name).first, 'احمد');
    expect(exactFirst(found, '').first.name, 'أحمد سمير');
  });

  test('a query of dues becomes the filters of the contract', () {
    expect(query(contact: 'c1', direction: DueDirection.payable).parameters, {
      'sort': 'due_on',
      'filter[contact_id]': 'c1',
      'filter[direction]': 'payable',
      'filter[kind]': null,
      'filter[status]': 'open,partial',
      'filter[due_on][from]': null,
      'filter[due_on][to]': null,
    });
    expect(query(state: DueState.overdue).parameters, containsPair('filter[overdue]', 'true'));
    expect(query(state: DueState.overdue).parameters, isNot(contains('filter[status]')));
    expect(query(state: DueState.settled).parameters, containsPair('sort', '-created_at'));
    expect(query(state: DueState.all).parameters, isNot(contains('filter[status]')));
  });

  test('a due that was just saved is placed only in the lists it belongs to', () {
    final due = Due.fromJson(dueJson('d1', on: '2027-01-10'));
    expect(query().matches(due), isTrue);
    expect(query(contact: 'nour').matches(due), isFalse);
    expect(query(direction: DueDirection.payable).matches(due), isFalse);
    expect(query(state: DueState.overdue).matches(due), isFalse);
    expect(query(state: DueState.settled).matches(due), isFalse);
    expect(query(kind: DueKind.loan).matches(due), isFalse);
    expect(query(from: '2027-01-10', to: '2027-01-10').matches(due), isTrue);
    expect(query(from: '2027-01-11').matches(due), isFalse);
    expect(query(from: '2020-01-01').matches(Due.fromJson(dueJson('d2'))), isFalse);
  });

  test('the largest amounts and an unknown kind are read as they are', () {
    final due = Due.fromJson(dueJson('d1', amount: 9007199254740991, kind: 'from_the_future'));
    expect(due.amount.amount, 9007199254740991);
    expect(due.kind, DueKind.other);
  });
}
