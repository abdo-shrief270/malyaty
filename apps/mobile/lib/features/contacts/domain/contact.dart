import '../../../app/workspace/choice_screen.dart' show searchable;
import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../../core/text/digits.dart';

/// What a contact is to the workspace. One can be several of these. [name] is the API's value for the filter.
enum ContactRole {
  client,
  vendor,
  employee,
  person;

  /// The flag on a contact.
  String get field => 'is_$name';
}

/// What a new contact most likely is, ticked for them in its form: somebody they know in a personal workspace, a client
/// when money comes in for a freelancer. Null where it could be either. [persona] is the one of the workspace.
ContactRole? usualRole(String? persona, {bool moneyIn = false}) => switch (persona) {
  'essentials' => ContactRole.person,
  'freelancer' when moneyIn => ContactRole.client,
  _ => null,
};

/// A contact as other records carry it: `{ id, name }`. What the contact picker takes and returns.
class ContactSummary {
  const ContactSummary({required this.id, required this.name});

  factory ContactSummary.fromJson(Json json) => ContactSummary(id: asString(json['id']), name: asString(json['name']));

  final String id;
  final String name;
}

/// What is still open with a contact, one amount for each currency. Amounts of different currencies are never added.
class OpenBalance {
  const OpenBalance({required this.receivable, required this.payable});

  factory OpenBalance.fromJson(Json json) => OpenBalance(
    receivable: asJsonList(json['receivable']).map(Money.fromJson).toList(),
    payable: asJsonList(json['payable']).map(Money.fromJson).toList(),
  );

  /// The contact owes the workspace.
  final List<Money> receivable;

  /// The workspace owes the contact.
  final List<Money> payable;

  bool get isEmpty => receivable.isEmpty && payable.isEmpty;
}

/// `GET /contacts/{id}/balance`: what is open, and what it comes to in the base currency at today's rates.
class ContactBalance {
  const ContactBalance({required this.open, required this.net, required this.isConverted, required this.unconverted});

  factory ContactBalance.fromJson(Json json) {
    final base = asJson(json['in_base']);
    return ContactBalance(
      open: OpenBalance.fromJson(json),
      net: Money.fromJson(asJson(base['net'])),
      isConverted: asBool(base['is_converted']),
      unconverted: asStringList(base['unconverted_currencies']),
    );
  }

  final OpenBalance open;

  /// What the contact owes minus what is owed to them. Negative when the workspace owes more.
  final Money net;

  /// Whether other currencies are in [net], at today's rates.
  final bool isConverted;

  /// Currencies without a rate: their amounts are missing from [net].
  final List<String> unconverted;
}

/// A client, a vendor, an employee or a person (`Contact` in packages/contracts/openapi/contacts.yaml).
class Contact extends ContactSummary {
  const Contact({
    required super.id,
    required super.name,
    this.phone,
    this.email,
    this.notes,
    this.roles = const {},
    this.linkedUserId,
    this.isArchived = false,
    this.balance,
    this.canUpdate = false,
    this.canDelete = false,
  });

  factory Contact.fromJson(Json json) {
    final can = asJson(json['can']);
    final balance = json['balance'];
    return Contact(
      id: asString(json['id']),
      name: asString(json['name']),
      phone: asStringOrNull(json['phone']),
      email: asStringOrNull(json['email']),
      notes: asStringOrNull(json['notes']),
      roles: {
        for (final role in ContactRole.values)
          if (asBool(json[role.field])) role,
      },
      linkedUserId: asStringOrNull(json['linked_user_id']),
      isArchived: asBool(json['is_archived']),
      balance: balance is Json ? OpenBalance.fromJson(balance) : null,
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
    );
  }

  /// The part of a contact that the list shows. Only this is kept on the phone: these are personal data of people who do
  /// not use the app, so no phone number, email address or note.
  static Json forPhone(Json json) => {
    'id': json['id'],
    'name': json['name'],
    for (final role in ContactRole.values) role.field: json[role.field],
    'is_archived': json['is_archived'],
    'balance': json['balance'],
  };

  final String? phone;
  final String? email;
  final String? notes;
  final Set<ContactRole> roles;

  /// The member of the workspace this contact is.
  final String? linkedUserId;
  final bool isArchived;

  /// Null for a member who may not see dues.
  final OpenBalance? balance;

  /// Also decides about archiving and restoring it.
  final bool canUpdate;
  final bool canDelete;
}

/// Which contacts a list asks for. An empty [search] and no [role] mean all of them.
typedef ContactQuery = ({String search, ContactRole? role, bool archived});

extension ContactQueryMatch on ContactQuery {
  /// Whether the list shows [contact], as far as the app can tell: the API decides when it is loaded again.
  bool matches(Contact contact) =>
      contact.isArchived == archived &&
      (role == null || contact.roles.contains(role)) &&
      searchKey('${contact.name}\n${contact.email ?? ''}\n${contact.phone ?? ''}').contains(searchKey(search));
}

/// Text as names are compared: like the API, without case, vowel marks and the letters people write one for another.
String searchKey(String text) => searchable(westernDigits(text.trim()));

/// The contacts whose whole name is what was searched for come first; the rest keeps the order of the API.
List<T> exactFirst<T extends ContactSummary>(List<T> contacts, String search) {
  final key = searchKey(search);
  if (key.isEmpty) return contacts;
  bool exact(T contact) => searchKey(contact.name) == key;
  return [...contacts.where(exact), ...contacts.where((contact) => !exact(contact))];
}
