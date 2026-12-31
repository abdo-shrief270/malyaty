import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/contact.dart';
import '../domain/due.dart';

/// A member of the workspace a contact can be linked to.
typedef LinkableMember = ({String userId, String name, bool isMe});

/// The routes of packages/contracts/openapi/contacts.yaml.
class ContactsApi {
  const ContactsApi(this._api);

  final ApiClient _api;

  static const _pageSize = '50';

  // Contacts -----------------------------------------------------------------------------------------------------

  /// One page, by name, as the API sent it.
  Future<Json> contactsRaw(ContactQuery query, {String? cursor}) => _api.get(
    '/contacts',
    query: {
      'limit': _pageSize,
      'cursor': cursor,
      'filter[search]': query.search.isEmpty ? null : query.search,
      'filter[role]': query.role?.name,
      'filter[is_archived]': '${query.archived}',
    },
  );

  Future<Contact> contact(String id) async => Contact.fromJson(_record(await _api.get('/contacts/$id')));

  Future<Contact> createContact(Json body) async => Contact.fromJson(_record(await _api.post('/contacts', body: body)));

  /// [changes] holds only what changes.
  Future<Contact> updateContact(String id, Json changes) async =>
      Contact.fromJson(_record(await _api.patch('/contacts/$id', body: changes)));

  Future<void> deleteContact(String id) => _api.delete('/contacts/$id');

  Future<ContactBalance> balance(String id) async {
    final data = asJson((await _api.get('/contacts/$id/balance'))['data']);
    if (data['in_base'] is! Json) throw const ServerFailure(code: 'unexpected_response');
    return ContactBalance.fromJson(data);
  }

  // Dues ---------------------------------------------------------------------------------------------------------

  Future<Json> duesRaw(DueQuery query, {String? cursor}) =>
      _api.get('/dues', query: {'limit': _pageSize, 'cursor': cursor, ...query.parameters});

  /// The widgets [keys] of the home page by key (packages/contracts/openapi/dashboard.yaml), as the API sent them. What the API has
  /// no data for is null.
  Future<Json> widgetsRaw(List<String> keys) async {
    final json = await _api.get('/dashboard', query: {'keys': keys.join(',')});
    return {for (final widget in asJsonList(json['widgets'])) asString(widget['key']): widget['data']};
  }

  Future<Due> due(String id) async => Due.fromJson(_record(await _api.get('/dues/$id')));

  Future<Due> createDue(Json body, {required IdempotencyKey once}) async =>
      Due.fromJson(_record(await _api.post('/dues', body: body, idempotency: once)));

  Future<Due> updateDue(String id, Json changes) async =>
      Due.fromJson(_record(await _api.patch('/dues/$id', body: changes)));

  Future<void> deleteDue(String id) => _api.delete('/dues/$id');

  /// Records a payment, or links a transaction that is there. [payment] is the new one.
  Future<({Due due, DuePayment? payment})> settle(String id, Json body, {required IdempotencyKey once}) async {
    final json = await _api.post('/dues/$id/settle', body: body, idempotency: once);
    final due = Due.fromJson(_record(json));
    final paymentId = asJson(json['meta'])['payment_id'];
    return (due: due, payment: due.payments.where((payment) => payment.id == paymentId).firstOrNull);
  }

  Future<void> removePayment(String dueId, String paymentId) => _api.delete('/dues/$dueId/payments/$paymentId');

  /// Without an id nobody knows what the answer is about: the same as no answer.
  static Json _record(Json json) {
    final data = asJson(json['data']);
    return asString(data['id']).isEmpty ? throw const ServerFailure(code: 'unexpected_response') : data;
  }

  // Members ------------------------------------------------------------------------------------------------------

  /// The active members (packages/contracts/openapi/tenancy.yaml), to say who a linked contact is. The settings' own list leaves
  /// out the id of the user, which is what a contact is linked to. [goOn] is asked before every further page.
  Future<List<LinkableMember>> members({required bool Function() goOn}) async {
    final members = <LinkableMember>[];
    String? cursor;
    for (var page = 0; page < 20; page++) {
      final json = await _api.get('/members', query: {'limit': '100', 'filter[status]': 'active', 'cursor': cursor});
      for (final member in asJsonList(json['data'])) {
        final user = asJson(member['user']);
        final id = asString(user['id']);
        if (id.isNotEmpty) {
          members.add((userId: id, name: asString(user['name']), isMe: asBool(member['is_me'])));
        }
      }
      cursor = asStringOrNull(asJson(json['meta'])['next_cursor']);
      if (cursor == null || !goOn()) break;
    }
    return members;
  }
}

final contactsApiProvider = Provider<ContactsApi>((ref) => ContactsApi(ref.watch(apiClientProvider)));
