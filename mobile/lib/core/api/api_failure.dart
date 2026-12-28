/// What a call to the API can fail with. The API's error shape is `{ error: { code, message, details } }`
/// (docs/03-api.md); each failure keeps the stable [code], the [message] the API wrote in the request language and
/// the [details].
sealed class ApiFailure implements Exception {
  const ApiFailure({required this.code, this.message = '', this.status, this.details = const {}});

  /// Stable and machine-readable, such as `validation_failed` or `module_disabled`.
  final String code;

  /// For people, already in the app's language. Empty when the failure did not come from the API.
  final String message;
  final int? status;
  final Map<String, dynamic> details;

  @override
  String toString() => '$runtimeType($code${status == null ? '' : ', $status'})';
}

/// No answer: no connection, a timeout, or an address that does not resolve.
final class NetworkFailure extends ApiFailure {
  const NetworkFailure() : super(code: 'network');
}

/// A file to upload could not be read on the phone. Nothing was sent.
final class FileFailure extends ApiFailure {
  const FileFailure() : super(code: 'file_unreadable');
}

/// `401`: the token is missing, revoked or expired. The session is ended locally when this happens.
final class UnauthenticatedFailure extends ApiFailure {
  const UnauthenticatedFailure({super.message, super.details}) : super(code: 'unauthenticated', status: 401);
}

/// `403` with a code: `forbidden`, `workspace_forbidden`, `module_disabled`, `cannot_grant_more`,
/// `two_factor_required`, `email_not_verified`, `invite_email_mismatch`...
final class ForbiddenFailure extends ApiFailure {
  const ForbiddenFailure({required super.code, super.message, super.details}) : super(status: 403);

  /// The permission keys the caller lacks, for `cannot_grant_more`.
  List<String> get missingPermissions => _strings(details['permissions']);
}

final class NotFoundFailure extends ApiFailure {
  const NotFoundFailure({super.code = 'not_found', super.message, super.details}) : super(status: 404);
}

/// `409`: the present state refuses the action (`already_member`, `role_in_use`, `module_required`...).
final class ConflictFailure extends ApiFailure {
  const ConflictFailure({required super.code, super.message, super.details}) : super(status: 409);

  /// The modules that still need this one, for `module_required`.
  List<String> get dependants => _strings(details['dependants']);
}

/// `422 validation_failed`, with the messages per field name.
final class ValidationFailure extends ApiFailure {
  const ValidationFailure({super.message, super.details, this.fields = const {}})
    : super(code: 'validation_failed', status: 422);

  final Map<String, List<String>> fields;

  /// The first message for [field], or null when the field passed.
  String? first(String field) {
    final messages = fields[field];
    return messages == null || messages.isEmpty ? null : messages.first;
  }
}

/// `422` with any other code: a rule refuses the request (`invalid_credentials`, `two_factor_invalid`,
/// `invite_invalid`, `module_unavailable`, `owner_is_fixed`...).
final class UnprocessableFailure extends ApiFailure {
  const UnprocessableFailure({required super.code, super.message, super.details}) : super(status: 422);
}

/// `429 rate_limited`.
final class RateLimitedFailure extends ApiFailure {
  const RateLimitedFailure({super.message, super.details, this.retryAfterSeconds})
    : super(code: 'rate_limited', status: 429);

  final int? retryAfterSeconds;
}

/// `429 quota_exceeded`: the plan's limit for [metric] is used up until [resetsOn].
final class QuotaExceededFailure extends ApiFailure {
  const QuotaExceededFailure({super.message, super.details, this.metric, this.resetsOn})
    : super(code: 'quota_exceeded', status: 429);

  final String? metric;
  final String? resetsOn;
}

/// A `5xx`, any other status, or an answer that is not the documented shape.
final class ServerFailure extends ApiFailure {
  const ServerFailure({super.code = 'server_error', super.message, super.status, super.details});
}

List<String> _strings(Object? value) => value is List ? value.whereType<String>().toList() : const [];
