import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/settings/data/settings_api.dart';
import '../../../app/settings/module_names.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import 'accounts_providers.dart';

/// Says what adding an account did after its form is gone. It keeps what it needs from [context], because the form is
/// closed by then, by its own success or by a user who did not wait.
class AccountNotices {
  AccountNotices(BuildContext context)
    : _messenger = ScaffoldMessenger.of(context),
      _strings = context.strings,
      _container = ProviderScope.containerOf(context, listen: false);

  final ScaffoldMessengerState _messenger;
  final AppStrings _strings;
  final ProviderContainer _container;

  void say(String message) => _show(SnackBar(content: Text(message)));

  /// [name] was added, and [modules] were switched on for the workspace by it (docs/04-modules-and-onboarding.md §5).
  /// Whoever may switch modules can take that back here.
  void added(String name, List<String> modules) {
    final added = _strings.t('accounts.added', {'name': name});
    if (modules.isEmpty) return say(added);
    final names = modules.map((key) => moduleName(_strings, key)).join(_strings.t('common.list_separator'));
    final owner = _container.read(accountsOwnerProvider);
    _show(
      SnackBar(
        key: const Key('modules-notice'),
        content: Text('$added ${_strings.t('accounts.module_on', {'modules': names})}'),
        // Long enough to read it and to decide. The feature can still be turned off in "Features" later.
        duration: const Duration(seconds: 12),
        persist: false,
        action: !_container.read(canProvider('entitlements.manage'))
            ? null
            : SnackBarAction(label: _strings.t('accounts.undo'), onPressed: () => _undo(owner, modules)),
      ),
    );
  }

  Future<void> _undo(String owner, List<String> modules) async {
    // Another workspace or another user since: its modules are not ours to touch.
    if (_container.read(accountsOwnerProvider) != owner) return;
    String message;
    try {
      // What was switched on last goes first: it may need the others.
      for (final key in modules.reversed) {
        await _container.read(settingsApiProvider).switchModule(key, enabled: false);
      }
      message = modules
          .map((key) => _strings.t('features.turned_off', {'module': moduleName(_strings, key)}))
          .join(' ');
    } on ApiFailure catch (failure) {
      message = failureMessage(_strings, failure);
    }
    // Also after a failure: some may be off, or the answer was lost.
    _container
      ..invalidate(capabilitiesLoaderProvider)
      ..invalidate(modulesProvider);
    say(message);
  }

  void _show(SnackBar bar) {
    if (!_messenger.mounted) return;
    _messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(bar);
  }
}
