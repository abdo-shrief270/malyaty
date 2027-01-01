import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../time_tracking/time_tracking_feature.dart' show TimeEntry;
import '../domain/invoice.dart';
import '../domain/settings.dart';

/// The routes of packages/contracts/openapi/invoicing.yaml.
class InvoicingApi {
  const InvoicingApi(this._api);

  final ApiClient _api;

  static const _pageSize = '25';

  /// One page, the newest first, as the API sent it.
  Future<Json> invoicesRaw(InvoiceQuery query, {String? cursor}) =>
      _api.get('/invoices', query: {'limit': _pageSize, 'cursor': cursor, ...query.parameters});

  /// The widget `invoices_unpaid` of the home page (packages/contracts/openapi/dashboard.yaml), as the API sent it. Null
  /// when it has no data for it.
  Future<Json?> unpaidRaw() async {
    final json = await _api.get('/dashboard', query: {'keys': 'invoices_unpaid'});
    final widget = asJsonList(json['widgets']).where((widget) => widget['key'] == 'invoices_unpaid').firstOrNull;
    return widget?['data'] is Json ? asJson(widget!['data']) : null;
  }

  Future<FullInvoice> invoice(String id) async => _invoice(await _api.get('/invoices/$id'));

  Future<FullInvoice> create(Json body, {required IdempotencyKey once}) async =>
      _invoice(await _api.post('/invoices', body: body, idempotency: once));

  /// [changes] holds only what changes.
  Future<FullInvoice> update(String id, Json changes) async =>
      _invoice(await _api.patch('/invoices/$id', body: changes));

  Future<void> delete(String id) => _api.delete('/invoices/$id');

  /// Gives a draft its number and makes it count, for somebody who sends it by hand.
  Future<FullInvoice> issue(String id, {required IdempotencyKey once}) async =>
      _invoice(await _api.post('/invoices/$id/issue', idempotency: once));

  /// Emails it. A draft gets its number first.
  Future<FullInvoice> send(String id, Json body, {required IdempotencyKey once}) async =>
      _invoice(await _api.post('/invoices/$id/send', body: body, idempotency: once));

  /// Records a payment. [payment] is the new one.
  Future<({FullInvoice invoice, InvoicePayment? payment})> pay(
    String id,
    Json body, {
    required IdempotencyKey once,
  }) async {
    final json = await _api.post('/invoices/$id/pay', body: body, idempotency: once);
    final invoice = _invoice(json);
    final paymentId = asJson(json['meta'])['payment_id'];
    return (invoice: invoice, payment: invoice.payments.where((payment) => payment.id == paymentId).firstOrNull);
  }

  Future<FullInvoice> cancel(String id) async => _invoice(await _api.post('/invoices/$id/void'));

  /// The time of the project [projectId] that is on a draft already, with the [ids] it names. Asked for page by page until
  /// all of it is found.
  Future<List<TimeEntry>> timeOnDraft(String projectId, Set<String> ids) async {
    final found = <TimeEntry>[];
    String? cursor;
    while (found.length < ids.length) {
      final json = await _api.get(
        '/time-entries',
        query: {
          'limit': '100',
          'cursor': cursor,
          'filter[project_id]': projectId,
          'filter[billable]': 'true',
          'filter[invoiced]': 'true',
        },
      );
      found.addAll(asJsonList(json['data']).map(TimeEntry.fromJson).where((entry) => ids.contains(entry.id)));
      cursor = asStringOrNull(asJson(json['meta'])['next_cursor']);
      if (cursor == null) break;
    }
    return found;
  }

  /// The client [contactId] as an invoice prints it.
  Future<InvoiceClient> client(String contactId) async =>
      InvoiceClient.fromJson(asJson((await _api.get('/contacts/$contactId'))['data']));

  Future<DownloadedFile> pdf(String id) => _api.download('/invoices/$id/pdf');

  // Settings -----------------------------------------------------------------------------------------------------

  Future<InvoiceSettings> settings() async => _settings(await _api.get('/invoice-settings'));

  /// [changes] holds only what changes; the parts of the next number go together.
  Future<InvoiceSettings> saveSettings(Json changes) async =>
      _settings(await _api.patch('/invoice-settings', body: changes));

  /// It takes the place of the one that is there, so it can be sent again.
  Future<InvoiceSettings> putLogo(UploadFile file) async =>
      _settings(await _api.upload('/invoice-settings/logo', files: [file], method: 'PUT'));

  Future<void> removeLogo() => _api.delete('/invoice-settings/logo');

  /// Without an id nobody knows what the answer is about: the same as no answer.
  static FullInvoice _invoice(Json json) {
    final data = asJson(json['data']);
    if (asString(data['id']).isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return FullInvoice.fromJson(data);
  }

  static InvoiceSettings _settings(Json json) {
    final data = asJson(json['data']);
    if (asString(data['next_number_text']).isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return InvoiceSettings.fromJson(data);
  }
}

final invoicingApiProvider = Provider<InvoicingApi>((ref) => InvoicingApi(ref.watch(apiClientProvider)));
