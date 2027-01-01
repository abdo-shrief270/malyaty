import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/settings/data/settings_api.dart';
import '../../../app/settings/module_names.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import 'work_loading.dart';

/// Says that a project was saved, also after its form is gone.
class ProjectNotices extends LateMessages {
  ProjectNotices(super.context) : _container = ProviderScope.containerOf(context, listen: false);

  final ProviderContainer _container;

  /// [done] is what was done, and [modules] were switched on for the workspace by it: time, by a project paid by the hour.
  /// Whoever may switch modules can take that back here.
  void saved(String done, List<String> modules) {
    if (modules.isEmpty) return say(done);
    // The new entries of the navigation are there with the next answer.
    _container.invalidate(capabilitiesLoaderProvider);
    final names = modules.map((key) => moduleName(strings, key)).join(strings.t('common.list_separator'));
    final owner = _container.read(workOwnerProvider);
    show(
      SnackBar(
        key: const Key('modules-notice'),
        content: Text('$done ${strings.t('projects.modules.text', {'modules': names})}'),
        // Long enough to read it and to decide. The feature can still be turned off in "Features" later.
        duration: const Duration(seconds: 12),
        persist: false,
        action: !_container.read(canProvider('entitlements.manage'))
            ? null
            : SnackBarAction(label: strings.t('projects.modules.undo'), onPressed: () => _undo(owner, modules)),
      ),
    );
  }

  Future<void> _undo(String owner, List<String> modules) async {
    // Another workspace or another user since: its modules are not ours to touch.
    if (_container.read(workOwnerProvider) != owner) return;
    String message;
    try {
      // What was switched on last goes first: it may need the others.
      for (final key in modules.reversed) {
        await _container.read(settingsApiProvider).switchModule(key, enabled: false);
      }
      message = modules.map((key) => strings.t('features.turned_off', {'module': moduleName(strings, key)})).join(' ');
    } on ApiFailure catch (failure) {
      message = failureMessage(strings, failure);
    }
    // Also after a failure: some may be off, or the answer was lost.
    _container
      ..invalidate(capabilitiesLoaderProvider)
      ..invalidate(modulesProvider);
    say(message);
  }
}
