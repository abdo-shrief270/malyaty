import 'dart:async';
import 'dart:convert';
import 'dart:io' show File, FileSystemException;
import 'dart:typed_data';

import 'package:http/http.dart' as http;

import 'api_failure.dart';
import 'idempotency_key.dart';
import 'json.dart';

/// A file for [ApiClient.upload]. It is read when it is sent, so the same one can be sent again.
class UploadFile {
  /// Bytes in memory: a picture that was made smaller.
  const UploadFile.bytes(Uint8List this._bytes, {required this.name, this.field = 'file'}) : _path = null;

  /// A file on the phone, streamed from storage.
  const UploadFile.path(String this._path, {required this.name, this.field = 'file'}) : _bytes = null;

  final Uint8List? _bytes;
  final String? _path;

  /// With its extension. The API looks at the content itself to tell what it is.
  final String name;

  /// The name of the form field.
  final String field;

  /// What is in it, for a picture that has to be made smaller first. Throws a [FileFailure] when it is gone.
  Future<Uint8List> read() async {
    try {
      return _bytes ?? await File(_path!).readAsBytes();
    } on FileSystemException {
      throw const FileFailure();
    }
  }

  Future<http.MultipartFile> _part() async => _bytes != null
      ? http.MultipartFile.fromBytes(field, _bytes, filename: name)
      : await http.MultipartFile.fromPath(field, _path!, filename: name);
}

/// What [ApiClient.download] returns.
class DownloadedFile {
  const DownloadedFile({required this.bytes, this.contentType, this.name});

  final Uint8List bytes;

  /// Such as `application/pdf`, without parameters.
  final String? contentType;

  /// The name the API gave the file, without any folder. Null when it gave none.
  final String? name;
}

/// The one way the app talks to the API (docs/03-api.md). It adds the bearer token, `Accept-Language` and, on tenant
/// calls, `X-Workspace-Id`; it turns the API's error shape into an [ApiFailure]. The app is an online thin client:
/// nothing is retried or queued here, a failed write is reported to the person who made it.
///
/// Request bodies are never logged (CLAUDE.md rule 12).
class ApiClient {
  ApiClient({
    required http.Client httpClient,
    required String baseUrl,
    required this.readToken,
    required this.readLanguage,
    required this.readWorkspaceId,
    this.onUnauthenticated,
    this.onModuleDisabled,
    this.appVersion,
    this.timeout = const Duration(seconds: 20),
    this.transferTimeout = const Duration(minutes: 2),
  }) : _http = httpClient,
       _base = baseUrl.endsWith('/') ? baseUrl.substring(0, baseUrl.length - 1) : baseUrl;

  final http.Client _http;
  final String _base;

  /// The device token, or null when signed out.
  final String? Function() readToken;

  /// `ar` or `en`: the language the app is shown in.
  final String Function() readLanguage;

  /// The current workspace, or null when there is none yet.
  final String? Function() readWorkspaceId;

  /// Called with the token a request was sent with when the API answers `401`: the session is over.
  final void Function(String token)? onUnauthenticated;

  /// Called when the API answers `403 module_disabled`: the capabilities the UI was built from are stale.
  final void Function()? onModuleDisabled;

  /// Sent as `X-App-Version`.
  final String? appVersion;
  final Duration timeout;

  /// How long [upload] and [download] may take.
  final Duration transferTimeout;

  /// [workspace] is true for tenant routes (the default: most routes are) and false for the user-level ones
  /// (`/auth/...`, `/me`, `/me/devices`, `/me/workspaces`, `POST /workspaces`, `/invites/...`).
  Future<Json> get(String path, {Map<String, String?> query = const {}, bool workspace = true}) =>
      _send('GET', path, query: query, workspace: workspace);

  /// [authenticated] is false for the calls a guest makes (sign in, register, forgot password). [token] is sent
  /// instead of the session's: only sign-out needs it, because the phone forgets the token before the API answers.
  ///
  /// Every POST that moves money passes an [idempotency] key kept by its form (docs/03-api.md, "Idempotency"). [timeout]
  /// is for the few answers that take longer to make than the others.
  Future<Json> post(
    String path, {
    Json? body,
    bool workspace = true,
    bool authenticated = true,
    String? token,
    IdempotencyKey? idempotency,
    Duration? timeout,
  }) => _send(
    'POST',
    path,
    body: body,
    workspace: workspace,
    authenticated: authenticated,
    token: token,
    idempotency: idempotency,
    timeout: timeout,
  );

  Future<Json> patch(String path, {Json? body, bool workspace = true}) =>
      _send('PATCH', path, body: body, workspace: workspace);

  Future<Json> put(String path, {Json? body, bool workspace = true}) =>
      _send('PUT', path, body: body, workspace: workspace);

  Future<Json> delete(String path, {bool workspace = true}) => _send('DELETE', path, workspace: workspace);

  /// Sends [files] and [fields] as `multipart/form-data` (`POST /attachments`, `POST /imports`). [method] is `PUT` where
  /// the file takes the place of the one that is there (`PUT /invoice-settings/logo`).
  Future<Json> upload(
    String path, {
    required List<UploadFile> files,
    Map<String, String> fields = const {},
    bool workspace = true,
    IdempotencyKey? idempotency,
    String method = 'POST',
  }) async {
    final request = http.MultipartRequest(method, _uri(path, const {}));
    final token = _addHeaders(request, workspace: workspace);
    request.fields.addAll(fields);
    if (idempotency != null) {
      // The file itself cannot be compared cheaply: a form that lets the user pick another one calls `renew()`.
      final described = [
        path,
        fields,
        for (final file in files) '${file.field}:${file.name}:${file._path ?? file._bytes!.length}',
      ];
      request.headers['Idempotency-Key'] = idempotency.forBody(described);
    }
    try {
      for (final file in files) {
        request.files.add(await file._part());
      }
    } on Exception {
      // The picture was deleted, or the phone took back the permission to read it.
      throw const FileFailure();
    }
    final answer = _json(await _exchange(request, token, transferTimeout));
    idempotency?.renew();
    return answer;
  }

  /// Fetches something that is not JSON: an invoice's PDF, an attachment, an export. It is held in memory. Failures are
  /// the same as for any other call.
  Future<DownloadedFile> download(String path, {Map<String, String?> query = const {}, bool workspace = true}) async {
    final request = http.Request('GET', _uri(path, query));
    final token = _addHeaders(request, workspace: workspace, accept: 'application/json, */*;q=0.9');
    final response = await _exchange(request, token, transferTimeout);
    final contentType = response.headers['content-type']?.split(';').first.trim().toLowerCase();
    // The API serves no web pages: this is a hotel's or an airport's sign-in page.
    if (contentType == 'text/html') throw const ServerFailure(code: 'unexpected_response');
    return DownloadedFile(
      bytes: response.bodyBytes,
      contentType: contentType,
      name: _fileName(response.headers['content-disposition']),
    );
  }

  Future<Json> _send(
    String method,
    String path, {
    Map<String, String?> query = const {},
    Json? body,
    bool workspace = true,
    bool authenticated = true,
    String? token,
    IdempotencyKey? idempotency,
    Duration? timeout,
  }) async {
    final request = http.Request(method, _uri(path, query));
    final sentToken = _addHeaders(request, workspace: workspace, authenticated: authenticated, token: token);
    // The path is part of it: the same body sent to another route is another thing to do.
    if (idempotency != null) request.headers['Idempotency-Key'] = idempotency.forBody([path, body]);
    if (body != null) {
      request.headers['Content-Type'] = 'application/json';
      request.body = jsonEncode(body);
    }
    final answer = _json(await _exchange(request, sentToken, timeout ?? this.timeout));
    idempotency?.renew();
    return answer;
  }

  /// Returns the token the request is sent with.
  String? _addHeaders(
    http.BaseRequest request, {
    required bool workspace,
    bool authenticated = true,
    String? token,
    String accept = 'application/json',
  }) {
    if (authenticated) token ??= readToken();
    request.headers['Accept'] = accept;
    request.headers['Accept-Language'] = readLanguage();
    if (appVersion != null) request.headers['X-App-Version'] = appVersion!;
    if (token != null) request.headers['Authorization'] = 'Bearer $token';
    if (workspace) {
      final workspaceId = readWorkspaceId();
      // The API would answer the same; no reason to ask it.
      if (workspaceId == null) throw const ForbiddenFailure(code: 'workspace_forbidden');
      request.headers['X-Workspace-Id'] = workspaceId;
    }
    return token;
  }

  /// Sends the request and returns a 2xx answer; everything else is thrown as an [ApiFailure].
  Future<http.Response> _exchange(http.BaseRequest request, String? token, Duration timeout) async {
    final http.Response response;
    try {
      response = await _http.send(request).then(http.Response.fromStream).timeout(timeout);
    } on Exception {
      // A socket error, a TLS error, a timeout: for the user they are all "no connection".
      throw const NetworkFailure();
    }
    if (response.statusCode >= 200 && response.statusCode < 300) return response;

    final failure = _failure(response);
    if (failure is UnauthenticatedFailure && token != null) onUnauthenticated?.call(token);
    if (failure is ForbiddenFailure && failure.code == 'module_disabled') onModuleDisabled?.call();
    throw failure;
  }

  static Json _json(http.Response response) {
    final decoded = _decode(response);
    if (decoded is Map<String, dynamic>) return decoded;
    if (response.bodyBytes.isEmpty) return <String, dynamic>{};
    // Not the API: a hotel's or an airport's sign-in page answers 200 with HTML.
    throw const ServerFailure(code: 'unexpected_response');
  }

  /// The file name of a `Content-Disposition` header: `filename*=UTF-8''...` (which can be Arabic) before `filename=`.
  /// Only the last part of a path is kept, so a name can never lead out of the folder it is saved in.
  static String? _fileName(String? header) {
    if (header == null) return null;
    String? name;
    final encoded = RegExp(r"filename\*\s*=\s*utf-8''([^;]+)", caseSensitive: false).firstMatch(header)?.group(1);
    if (encoded != null) {
      try {
        name = Uri.decodeComponent(encoded.trim());
      } on ArgumentError {
        name = null;
      }
    }
    name ??= RegExp(
      r'filename\s*=\s*("([^"]*)"|[^;]+)',
      caseSensitive: false,
    ).firstMatch(header)?.group(1)?.replaceAll('"', '').trim();
    final last = name?.split(RegExp(r'[/\\]')).last;
    return last == null || last.isEmpty || last == '.' || last == '..' ? null : last;
  }

  Uri _uri(String path, Map<String, String?> query) {
    final uri = Uri.parse('$_base/api/v1$path');
    final present = {
      for (final entry in query.entries)
        if (entry.value != null) entry.key: entry.value!,
    };
    return present.isEmpty ? uri : uri.replace(queryParameters: present);
  }

  static Object? _decode(http.Response response) {
    if (response.bodyBytes.isEmpty) return null;
    try {
      return jsonDecode(utf8.decode(response.bodyBytes));
    } on FormatException {
      return null;
    }
  }

  static ApiFailure _failure(http.Response response) {
    final status = response.statusCode;
    final decoded = _decode(response);
    final error = decoded is Map<String, dynamic> && decoded['error'] is Map<String, dynamic>
        ? decoded['error'] as Map<String, dynamic>
        : const <String, dynamic>{};
    final code = error['code'] is String ? error['code'] as String : '';
    final message = error['message'] is String ? error['message'] as String : '';
    final details = error['details'] is Map<String, dynamic>
        ? error['details'] as Map<String, dynamic>
        : const <String, dynamic>{};

    switch (status) {
      case 401:
        return UnauthenticatedFailure(message: message, details: details);
      case 403:
        return ForbiddenFailure(code: code.isEmpty ? 'forbidden' : code, message: message, details: details);
      case 404:
        return NotFoundFailure(code: code.isEmpty ? 'not_found' : code, message: message, details: details);
      case 409:
        return ConflictFailure(code: code.isEmpty ? 'conflict' : code, message: message, details: details);
      case 422:
        if (code == 'validation_failed' || code.isEmpty) {
          return ValidationFailure(message: message, details: details, fields: _fields(details['fields']));
        }
        return UnprocessableFailure(code: code, message: message, details: details);
      case 429:
        if (code == 'quota_exceeded') {
          return QuotaExceededFailure(
            message: message,
            details: details,
            metric: details['metric'] is String ? details['metric'] as String : null,
            resetsOn: details['resets_on'] is String ? details['resets_on'] as String : null,
          );
        }
        final retryAfter = details['retry_after'];
        return RateLimitedFailure(
          message: message,
          details: details,
          retryAfterSeconds: retryAfter is int ? retryAfter : int.tryParse(response.headers['retry-after'] ?? ''),
        );
      default:
        return ServerFailure(
          code: code.isEmpty ? 'server_error' : code,
          message: message,
          status: status,
          details: details,
        );
    }
  }

  static Map<String, List<String>> _fields(Object? raw) {
    if (raw is! Map) return const {};
    return {
      for (final entry in raw.entries)
        if (entry.key is String && entry.value is List)
          entry.key as String: (entry.value as List).whereType<String>().toList(),
    };
  }
}
