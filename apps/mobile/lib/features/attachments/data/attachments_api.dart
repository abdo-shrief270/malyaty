import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/attachment.dart';
import '../domain/phone_files.dart';

/// The routes of packages/contracts/openapi/attachments.yaml.
class AttachmentsApi {
  const AttachmentsApi(this._api, this._http);

  final ApiClient _api;

  /// For the signed link alone, see [content].
  final http.Client _http;

  /// The API takes no idempotency key here: after a lost connection nobody knows whether the file arrived.
  Future<Attachment> upload(String recordType, String recordId, ChosenFile chosen) async {
    final json = await _api.upload(
      '/attachments',
      files: [chosen.file.upload],
      fields: {
        'attachable_type': recordType,
        'attachable_id': recordId,
        'kind': chosen.kind.name,
        if (chosen.kind.canExpire && chosen.expiresOn != null) 'expires_on': chosen.expiresOn!,
      },
    );
    return Attachment.fromJson(asJson(json['data']));
  }

  Future<void> delete(String id) => _api.delete('/attachments/$id');

  /// The file itself. It asks for a fresh link every time and lets go of it at once: the link opens the file for
  /// whoever holds it, so it is never kept, shown or logged.
  ///
  /// `ApiClient.download` is for the API's own paths and adds the bearer token and the workspace. The link needs
  /// neither and could lead to another host, so it is fetched without them.
  Future<Uint8List> content(String id) async {
    final json = await _api.get('/attachments/$id');
    final link = Uri.tryParse(asString(asJson(json['data'])['download_url']));
    if (link == null || !link.isAbsolute || !const {'http', 'https'}.contains(link.scheme)) {
      throw const ServerFailure(code: 'unexpected_response');
    }
    final http.Response response;
    try {
      response = await _http.get(link).timeout(_api.transferTimeout);
    } on Exception {
      // The exception holds the address: it goes no further.
      throw const NetworkFailure();
    }
    if (response.statusCode == 404) throw const NotFoundFailure();
    // The API serves no web pages: this is a hotel's or an airport's sign-in page.
    final isPage = response.headers['content-type']?.trim().toLowerCase().startsWith('text/html') ?? false;
    if (response.statusCode != 200 || isPage) {
      throw ServerFailure(code: 'unexpected_response', status: response.statusCode);
    }
    return response.bodyBytes;
  }
}

final attachmentsApiProvider = Provider<AttachmentsApi>(
  (ref) => AttachmentsApi(ref.watch(apiClientProvider), ref.watch(httpClientProvider)),
);
