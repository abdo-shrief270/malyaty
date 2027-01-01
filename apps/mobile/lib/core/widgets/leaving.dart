import 'package:material_ui/material_ui.dart';

import '../../app/app_strings.dart';
import 'sheets.dart';

/// Whether the page or sheet [context] belongs to is still open. False from the moment it is left, while it is moving
/// out of sight and its `State` is still mounted.
bool isPageOpen(BuildContext context) => context.mounted && (ModalRoute.of(context)?.isActive ?? false);

/// Closes a question or a sheet that is open on top of the page [context] belongs to.
void closeAbove(BuildContext context) {
  if (!isPageOpen(context)) return;
  final page = ModalRoute.of(context);
  Navigator.of(context).popUntil((route) => route == page || route.isFirst);
}

/// Closes the page or sheet [context] belongs to with [result], and whatever is open on top of it. For the answer to a
/// write: `Navigator.pop` would close only what is on top by then, and the form would stay to be sent again. Does
/// nothing when the page was left already.
void closePage<T>(BuildContext context, [T? result]) {
  if (!isPageOpen(context)) return;
  closeAbove(context);
  Navigator.of(context).pop(result);
}

/// Messages about something that can end after its page is closed: it keeps what it needs from [context].
class LateMessages {
  LateMessages(BuildContext context) : _messenger = ScaffoldMessenger.of(context), strings = context.strings;

  final ScaffoldMessengerState _messenger;
  final AppStrings strings;

  /// As `showAppMessage`.
  void say(String message) => show(SnackBar(content: Text(message)));

  void show(SnackBar bar) {
    if (_messenger.mounted) showMessageBar(_messenger, bar);
  }
}

/// Asks before a form is left by the back button or the back gesture: when something in it is [unsaved], and while it is
/// [saving]. What is on its way cannot be taken back, so the question then says that the result will be told, and the
/// form has to tell it with [LateMessages].
class LeaveGuard extends StatefulWidget {
  const LeaveGuard({super.key, required this.unsaved, required this.saving, this.savingMessage, required this.child});

  final bool unsaved;
  final bool saving;

  /// Instead of "It is still being saved. We will tell you how it went.", when leaving costs something.
  final String? savingMessage;
  final Widget child;

  @override
  State<LeaveGuard> createState() => _LeaveGuardState();
}

/// Whether some form that is open anywhere in the app holds what is not saved yet, or is being saved.
bool get isAnythingUnsaved => _LeaveGuardState._open.any((guard) => guard.widget.unsaved || guard.widget.saving);

class _LeaveGuardState extends State<LeaveGuard> {
  static final _open = <_LeaveGuardState>{};

  bool _asking = false;

  @override
  void initState() {
    super.initState();
    _open.add(this);
  }

  @override
  void dispose() {
    _open.remove(this);
    super.dispose();
  }

  @override
  void didUpdateWidget(LeaveGuard old) {
    super.didUpdateWidget(old);
    if (!_asking || !old.saving || widget.saving) return;
    // The save has failed: "it is still being saved" is not true any more, and the reason stands under the question.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted && _asking) closeAbove(context);
    });
  }

  Future<void> _ask() async {
    _asking = true;
    final saving = widget.saving;
    final leave = await showAppConfirm(
      context,
      title: context.t(saving ? 'leave.saving_title' : 'leave.title'),
      message: saving ? widget.savingMessage ?? context.t('leave.saving') : context.t('leave.help'),
      confirmLabel: context.t(saving ? 'leave.go' : 'leave.unsaved'),
      cancelLabel: context.t('leave.stay'),
      danger: !saving,
    );
    _asking = false;
    if (leave && mounted) closePage<void>(context);
  }

  @override
  Widget build(BuildContext context) => PopScope(
    canPop: !widget.unsaved && !widget.saving,
    onPopInvokedWithResult: (didPop, _) => didPop ? null : _ask(),
    child: widget.child,
  );
}
