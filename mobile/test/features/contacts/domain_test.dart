import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/contacts/domain/contact.dart';
import 'package:malyaty/features/contacts/domain/due.dart';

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
