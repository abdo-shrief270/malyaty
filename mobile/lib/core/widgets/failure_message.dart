import '../../app/app_strings.dart';
import '../../app/settings/module_names.dart';
import '../api/api_failure.dart';
import 'dates.dart';

/// The sentence to show for something that was thrown. The API already writes its messages in the request
/// language, so they are used as they are; the failures that need a clearer explanation than the API's one line,
/// and the ones that never reached the API, get the app's own words.
String failureMessage(AppStrings strings, Object error) {
  if (error is! ApiFailure) return strings.t('error.generic');

  String apiOr(String key) => error.message.isNotEmpty ? error.message : strings.t(key);

  switch (error) {
    case NetworkFailure():
      return strings.t('error.network');
    case FileFailure():
      return strings.t('error.file');
    case UnauthenticatedFailure():
      return strings.t('error.session_expired');
    case RateLimitedFailure(:final retryAfterSeconds):
      return retryAfterSeconds == null
          ? strings.t('error.rate_limited')
          : strings.t('error.rate_limited_seconds', {'seconds': retryAfterSeconds});
    case QuotaExceededFailure(:final resetsOn):
      return resetsOn == null
          ? apiOr('error.quota')
          : strings.t('error.quota_until', {'date': formatIsoDay(strings, resetsOn)});
    case ForbiddenFailure():
      return switch (error.code) {
        'cannot_grant_more' => strings.t('error.cannot_grant_more', {
          'permissions': error.missingPermissions
              .map((key) => permissionName(strings, key))
              .join(strings.t('common.list_separator')),
        }),
        'email_not_verified' => strings.t('error.email_not_verified'),
        'invite_email_mismatch' => strings.t('error.invite_email_mismatch'),
        'module_disabled' => strings.t('error.module_disabled'),
        'workspace_forbidden' => strings.t('error.workspace_forbidden'),
        'two_factor_required' => strings.t('error.two_factor_required'),
        _ => apiOr('error.forbidden'),
      };
    case NotFoundFailure():
      return apiOr('error.not_found');
    case ValidationFailure():
      return apiOr('error.validation');
    case ConflictFailure():
    case UnprocessableFailure():
    case ServerFailure():
      return apiOr('error.generic');
  }
}
