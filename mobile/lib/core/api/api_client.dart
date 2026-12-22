import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;

import 'api_failure.dart';
import 'json.dart';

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

  /// [workspace] is true for tenant routes (the default: most routes are) and false for the user-level ones
  /// (`/auth/...`, `/me`, `/me/devices`, `/me/workspaces`, `POST /workspaces`, `/invites/...`).
  Future<Json> get(String path, {Map<String, String?> query = const {}, bool workspace = true}) =>
      _send('GET', path, query: query, workspace: workspace);

  /// [authenticated] is false for the calls a guest makes (sign in, register, forgot password). [token] is sent
  /// instead of the session's: only sign-out needs it, because the phone forgets the token before the API answers.
  Future<Json> post(String path, {Json? body, bool workspace = true, bool authenticated = true, String? token}) =>
      _send('POST', path, body: body, workspace: workspace, authenticated: authenticated, token: token);

  Future<Json> patch(String path, {Json? body, bool workspace = true}) =>
      _send('PATCH', path, body: body, workspace: workspace);

  Future<Json> put(String path, {Json? body, bool workspace = true}) =>
      _send('PUT', path, body: body, workspace: workspace);

  Future<Json> delete(String path, {bool workspace = true}) => _send('DELETE', path, workspace: workspace);

  Future<Json> _send(
    String method,
    String path, {
    Map<String, String?> query = const {},
    Json? body,
    bool workspace = true,
    bool authenticated = true,
    String? token,
  }) async {
    if (authenticated) token ??= readToken();
    final request = http.Request(method, _uri(path, query));
    request.headers['Accept'] = 'application/json';
    request.headers['Accept-Language'] = readLanguage();
    if (appVersion != null) request.headers['X-App-Version'] = appVersion!;
    if (token != null) request.headers['Authorization'] = 'Bearer $token';
    if (workspace) {
      final workspaceId = readWorkspaceId();
      // The API would answer the same; no reason to ask it.
      if (workspaceId == null) throw const ForbiddenFailure(code: 'workspace_forbidden');
      request.headers['X-Workspace-Id'] = workspaceId;
    }
    if (body != null) {
      request.headers['Content-Type'] = 'application/json';
      request.body = jsonEncode(body);
    }

    final http.Response response;
    try {
      response = await _http.send(request).then(http.Response.fromStream).timeout(timeout);
    } on Exception {
      // A socket error, a TLS error, a timeout: for the user they are all "no connection".
      throw const NetworkFailure();
    }

    if (response.statusCode >= 200 && response.statusCode < 300) {
      final decoded = _decode(response);
      if (decoded is Map<String, dynamic>) return decoded;
      if (response.bodyBytes.isEmpty) return <String, dynamic>{};
      // Not the API: a hotel's or an airport's sign-in page answers 200 with HTML.
      throw const ServerFailure(code: 'unexpected_response');
    }

    final failure = _failure(response);
    if (failure is UnauthenticatedFailure && token != null) onUnauthenticated?.call(token);
    if (failure is ForbiddenFailure && failure.code == 'module_disabled') onModuleDisabled?.call();
    throw failure;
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
