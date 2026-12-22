import 'package:material_ui/material_ui.dart';

import '../../app/app_strings.dart';
import '../theme/app_theme.dart';
import 'app_button.dart';

/// Opens a bottom sheet with a title; the content scrolls and moves above the keyboard.
Future<T?> showAppSheet<T>(BuildContext context, {required String title, required WidgetBuilder builder}) {
  return showModalBottomSheet<T>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (sheetContext) => Padding(
      padding: EdgeInsetsDirectional.only(bottom: MediaQuery.viewInsetsOf(sheetContext).bottom),
      child: SingleChildScrollView(
        padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.gutter, 0, AppSpacing.gutter, AppSpacing.xl),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisSize: MainAxisSize.min,
          children: [
            Semantics(header: true, child: Text(title, style: AppText.sectionTitle)),
            const SizedBox(height: AppSpacing.lg),
            builder(sheetContext),
          ],
        ),
      ),
    ),
  );
}

/// Asks before something that cannot be undone or that affects another person. Returns true when confirmed.
Future<bool> showAppConfirm(
  BuildContext context, {
  required String title,
  required String message,
  required String confirmLabel,
  String? cancelLabel,
  bool danger = false,
}) async {
  final confirmed = await showDialog<bool>(
    context: context,
    builder: (dialogContext) => AlertDialog(
      title: Text(title),
      content: Text(message),
      actionsPadding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.lg, 0, AppSpacing.lg, AppSpacing.lg),
      actions: [
        AppButton(
          label: cancelLabel ?? dialogContext.t('common.cancel'),
          kind: AppButtonKind.text,
          expand: false,
          onPressed: () => Navigator.of(dialogContext).pop(false),
        ),
        AppButton(
          label: confirmLabel,
          kind: danger ? AppButtonKind.danger : AppButtonKind.primary,
          expand: false,
          onPressed: () => Navigator.of(dialogContext).pop(true),
        ),
      ],
    ),
  );
  return confirmed ?? false;
}

/// A short message at the bottom of the screen: the result of an action.
void showAppMessage(BuildContext context, String message) {
  ScaffoldMessenger.of(context)
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(content: Text(message)));
}
