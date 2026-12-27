import 'package:material_ui/material_ui.dart';

import '../../app/app_strings.dart';
import '../theme/app_theme.dart';
import 'app_button.dart';
import 'app_page.dart';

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
void showAppMessage(BuildContext context, String message) =>
    showMessageBar(ScaffoldMessenger.of(context), SnackBar(content: Text(message)));

/// Shows [bar] instead of the message that is there, above the button that is pinned at the bottom of the page: the next
/// thing to do is often under it. A page often closes right after it said something, so this looks at the one that is in
/// front once the frame is done. Taken from [bar] are what it says, its action and how long it stays.
void showMessageBar(ScaffoldMessengerState messenger, SnackBar bar) {
  WidgetsBinding.instance
    ..addPostFrameCallback((_) {
      if (!messenger.mounted) return;
      final pinned = _pinnedHeight(messenger.context as Element);
      messenger
        ..hideCurrentSnackBar()
        ..showSnackBar(
          SnackBar(
            key: bar.key,
            content: bar.content,
            action: bar.action,
            duration: bar.duration,
            persist: bar.persist,
            margin: pinned == null
                ? null
                : EdgeInsetsDirectional.fromSTEB(
                    AppSpacing.gutter,
                    AppSpacing.sm,
                    AppSpacing.gutter,
                    // What `AppPage` leaves under its button, and a little over it.
                    AppSpacing.lg + pinned + AppSpacing.sm,
                  ),
          ),
        );
    })
    ..ensureVisualUpdate();
}

/// How high the `bottom` of the [AppPage] in front is. Null when it has none, and when something else is in front. A page
/// can be a tab with the bar of the app under it, where no `Scaffold` knows of both, so it is measured.
double? _pinnedHeight(Element root) {
  double? height;
  void measure(Element element, Widget pinned) {
    if (identical(element.widget, pinned)) {
      height = switch (element.findRenderObject()) {
        RenderBox(hasSize: true, :final size) => size.height,
        _ => null,
      };
    } else {
      element.visitChildElements((child) => measure(child, pinned));
    }
  }

  void look(Element element) {
    if (element.widget case AppPage(:final bottom)) {
      final isInFront = (ModalRoute.of(element)?.isCurrent ?? false) && Visibility.of(element);
      if (isInFront && bottom != null) measure(element, bottom);
    } else {
      element.visitChildElements(look);
    }
  }

  look(root);
  return height;
}
