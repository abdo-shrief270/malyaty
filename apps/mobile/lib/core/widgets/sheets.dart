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
/// front once the frame is done. When another page comes in front while it is open, it moves over the button of that one.
/// Taken from [bar] are what it says, its action and how long it stays.
void showMessageBar(ScaffoldMessengerState messenger, SnackBar bar) {
  WidgetsBinding.instance
    ..addPostFrameCallback((now) => _place(messenger, bar, until: now + _entrance + bar.duration))
    ..ensureVisualUpdate();
}

/// How long a message takes to come and to go, as `SnackBar` has it.
const _entrance = Duration(milliseconds: 250);

/// Shows [bar] over a pinned button that is [pinned] high, or the one of the page in front, and again when another
/// height is in front before it leaves at [until]. One that [moves] is there at once.
void _place(
  ScaffoldMessengerState messenger,
  SnackBar bar, {
  required Duration until,
  double? pinned,
  bool moves = false,
}) {
  if (!messenger.mounted) return;
  final root = messenger.context as Element;
  final height = moves ? pinned : _pageInFront(root)?.pinned;
  // The one before is gone at once: a messenger with two of them cannot change how they come and go.
  messenger.removeCurrentSnackBar();
  var isOpen = true;
  final shown = messenger.showSnackBar(
    SnackBar(
      key: bar.key,
      content: bar.content,
      action: bar.action,
      duration: moves ? until - WidgetsBinding.instance.currentFrameTimeStamp : bar.duration,
      persist: bar.persist,
      margin: height == null
          ? null
          : EdgeInsetsDirectional.fromSTEB(
              AppSpacing.gutter,
              AppSpacing.sm,
              AppSpacing.gutter,
              // What `AppPage` leaves under its button, and a little over it.
              AppSpacing.lg + height + AppSpacing.sm,
            ),
    ),
    snackBarAnimationStyle: AnimationStyle(duration: moves ? Duration.zero : _entrance, reverseDuration: _entrance),
  );
  shown.closed.whenComplete(() => isOpen = false);

  // Looks after every frame there is anyway. A question or a sheet in front leaves the message where it is.
  void look(Duration now) {
    if (!isOpen || !messenger.mounted) return;
    final page = _pageInFront(root);
    if (page == null || page.pinned == height) {
      WidgetsBinding.instance.addPostFrameCallback(look);
    } else if (until > now || (bar.persist ?? bar.action != null)) {
      _place(messenger, bar, until: until, pinned: page.pinned, moves: true);
    }
  }

  WidgetsBinding.instance.addPostFrameCallback(look);
}

/// The [AppPage] in front, with how high its `bottom` is, null when it has none. Null when something else is in front. A
/// page can be a tab with the bar of the app under it, where no `Scaffold` knows of both, so it is measured.
({double? pinned})? _pageInFront(Element root) {
  ({double? pinned})? front;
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
      if (!(ModalRoute.of(element)?.isCurrent ?? false) || !Visibility.of(element)) return;
      if (bottom != null) measure(element, bottom);
      front = (pinned: height);
    } else {
      element.visitChildElements(look);
    }
  }

  look(root);
  return front;
}
