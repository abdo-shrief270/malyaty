import 'package:material_ui/material_ui.dart';

import '../../app/app_strings.dart';
import '../api/api_failure.dart';
import '../theme/app_theme.dart';
import 'failure_message.dart';

/// The message for [field] when [error] is the API's `422 validation_failed` (or the form's own check).
String? fieldError(Object? error, String field) => error is ValidationFailure ? error.first(field) : null;

/// A local validation result in the same shape as the API's, so a form shows both the same way.
ValidationFailure localValidation(Map<String, String> messages) => ValidationFailure(
  fields: {
    for (final entry in messages.entries) entry.key: [entry.value],
  },
);

/// The sentence under a form for a failure that is not about one of its [fields]: wrong password, no connection,
/// too many attempts. Shows nothing when there is no error or when the fields already say it.
class FormError extends StatelessWidget {
  const FormError(this.error, {super.key, this.fields = const []});

  final Object? error;

  /// The field names this form shows messages for.
  final List<String> fields;

  @override
  Widget build(BuildContext context) {
    final error = this.error;
    if (error == null) return const SizedBox.shrink();
    if (error is ValidationFailure && error.fields.keys.any(fields.contains)) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
      child: Semantics(
        liveRegion: true,
        child: Text(
          failureMessage(context.strings, error),
          key: const Key('form-error'),
          style: AppText.body.copyWith(color: AppColors.danger),
        ),
      ),
    );
  }
}
