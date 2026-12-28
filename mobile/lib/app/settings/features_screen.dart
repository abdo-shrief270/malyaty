import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import 'data/settings_api.dart';
import 'data/settings_models.dart';
import 'module_names.dart';

/// The features page (docs/04 §5): every module from `GET /modules` with its state. A member with
/// `entitlements.manage` switches modules on and off for the workspace; any member can hide a module that is on
/// for themself (`PUT /me/ui-prefs`), which changes nothing for anyone else.
///
/// Switching on also switches on what the module requires; switching off is refused while another module needs it
/// (`409 module_required`), and some modules cannot be switched on here at all (`422 module_unavailable`). Each
/// case is explained in words.
class FeaturesScreen extends ConsumerStatefulWidget {
  const FeaturesScreen({super.key});

  @override
  ConsumerState<FeaturesScreen> createState() => _FeaturesScreenState();
}

class _FeaturesScreenState extends ConsumerState<FeaturesScreen> {
  /// The module a write is running for.
  String? _busyKey;

  /// The answer of the last switch, shown at once instead of waiting for the list to load again.
  List<ModuleInfo>? _latest;

  String _names(Iterable<String> keys) =>
      keys.map((key) => moduleName(context.strings, key)).join(context.t('common.list_separator'));

  String _failureText(Object error, ModuleInfo module) {
    if (error is ConflictFailure && error.code == 'module_required') {
      final dependants = error.dependants.isEmpty ? module.requiredBy : error.dependants;
      return context.t('features.error.required', {
        'module': moduleName(context.strings, module.key),
        'dependants': _names(dependants),
      });
    }
    if (error is ApiFailure && error.code == 'module_unavailable') {
      return context.t(switch (error.details['reason']) {
        'plan' => 'features.unavailable.plan',
        'workspace_type' => 'features.unavailable.workspace_type',
        _ => 'features.unavailable.other',
      });
    }
    if (error is ApiFailure && error.code == 'module_is_core') return context.t('features.core_fixed');
    return failureMessage(context.strings, error);
  }

  Future<void> _switch(ModuleInfo module, bool enabled) async {
    setState(() => _busyKey = module.key);
    try {
      final result = await ref.read(settingsApiProvider).switchModule(module.key, enabled: enabled);
      if (!mounted) return;
      setState(() => _latest = result.modules);
      // Navigation, home and quick actions follow the modules.
      ref.invalidate(capabilitiesLoaderProvider);
      final others = result.changed.where((key) => key != module.key).toList();
      showAppMessage(
        context,
        enabled && others.isNotEmpty
            ? context.t('features.turned_on_with', {
                'module': moduleName(context.strings, module.key),
                'others': _names(others),
              })
            : context.t(enabled ? 'features.turned_on' : 'features.turned_off', {
                'module': moduleName(context.strings, module.key),
              }),
      );
    } on ApiFailure catch (failure) {
      if (mounted) showAppMessage(context, _failureText(failure, module));
    } finally {
      if (mounted) setState(() => _busyKey = null);
    }
  }

  Future<void> _hide(ModuleInfo module, bool hidden) async {
    setState(() => _busyKey = module.key);
    try {
      final api = ref.read(settingsApiProvider);
      // The PUT replaces everything, so the rest of the preferences is read first and sent back unchanged.
      final prefs = await api.uiPrefs();
      final modules = {...prefs.hiddenModules};
      hidden ? modules.add(module.key) : modules.remove(module.key);
      await api.saveUiPrefs(prefs.withHiddenModules(modules.toList()..sort()));
      if (!mounted) return;
      setState(() => _latest = null);
      ref.invalidate(modulesProvider);
      ref.invalidate(capabilitiesLoaderProvider);
    } on ApiFailure catch (failure) {
      if (mounted) showAppMessage(context, failureMessage(context.strings, failure));
    } finally {
      if (mounted) setState(() => _busyKey = null);
    }
  }

  @override
  Widget build(BuildContext context) {
    final loaded = ref.watch(modulesProvider);
    final modules = _latest == null ? loaded : AsyncData<List<ModuleInfo>>(_latest!);
    final canManage = ref.watch(canProvider('entitlements.manage'));

    return AppPage(
      title: context.t('features.title'),
      onRefresh: () async {
        setState(() => _latest = null);
        ref.invalidate(modulesProvider);
      },
      children: [
        Text(context.t(canManage ? 'features.intro_manage' : 'features.intro_member'), style: AppText.caption),
        const SectionGap(),
        AsyncBody<List<ModuleInfo>>(
          value: modules,
          onRetry: () => ref.invalidate(modulesProvider),
          loading: const LoadingBlocks(rows: 5),
          builder: (context, list) {
            if (list.isEmpty) return EmptyState(message: context.t('features.empty'));
            return Column(
              children: [
                for (final module in list) ...[
                  _ModuleCard(
                    module: module,
                    canManage: canManage,
                    busy: _busyKey == module.key,
                    locked: _busyKey != null,
                    requires: _names(module.requires),
                    onSwitch: (value) => _switch(module, value),
                    onHide: (value) => _hide(module, value),
                  ),
                  const SizedBox(height: AppSpacing.md),
                ],
              ],
            );
          },
        ),
      ],
    );
  }
}

class _ModuleCard extends StatelessWidget {
  const _ModuleCard({
    required this.module,
    required this.canManage,
    required this.busy,
    required this.locked,
    required this.requires,
    required this.onSwitch,
    required this.onHide,
  });

  final ModuleInfo module;
  final bool canManage;
  final bool busy;

  /// Another module's write is running: no second one is started beside it.
  final bool locked;
  final String requires;
  final ValueChanged<bool> onSwitch;
  final ValueChanged<bool> onHide;

  @override
  Widget build(BuildContext context) {
    final unavailable = module.state == 'unavailable';
    // A state as a word, never as a colour alone.
    final (String status, Color statusColor) = switch (module) {
      ModuleInfo(core: true) => (context.t('features.state.core'), AppColors.muted),
      ModuleInfo(state: 'unavailable', :final reason) => (
        context.t(switch (reason) {
          'plan' => 'features.unavailable.plan',
          'workspace_type' => 'features.unavailable.workspace_type',
          'role' => 'features.unavailable.role',
          _ => 'features.unavailable.other',
        }),
        AppColors.attention,
      ),
      ModuleInfo(state: 'hidden') => (context.t('features.state.hidden'), AppColors.muted),
      ModuleInfo(enabled: true) => (context.t('features.state.enabled'), AppColors.positive),
      _ => (context.t('features.state.available'), AppColors.muted),
    };
    final description = [
      ?moduleDescription(context.strings, module.key),
      if (module.requires.isNotEmpty) context.t('features.requires', {'modules': requires}),
    ].join(' ');
    final title = moduleName(context.strings, module.key);

    return AppListCard(
      key: ValueKey('module-${module.key}'),
      children: [
        if (canManage && !module.core && !unavailable)
          AppSwitchRow(
            key: ValueKey('module-switch-${module.key}'),
            title: title,
            caption: description.isEmpty ? null : description,
            status: status,
            statusColor: statusColor,
            value: module.enabled,
            onChanged: locked ? null : onSwitch,
          )
        else
          AppListRow(
            title: title,
            caption: description.isEmpty ? null : description,
            status: status,
            statusColor: statusColor,
            faded: unavailable,
          ),
        if (busy) const LinearProgressIndicator(minHeight: 2),
        // Hiding is the member's own choice, and only for a module that is on and can be switched off.
        if (module.enabled && !module.core && !unavailable)
          AppSwitchRow(
            key: ValueKey('module-show-${module.key}'),
            title: context.t('features.show_for_me'),
            caption: context.t('features.show_for_me_help'),
            value: !module.hidden,
            onChanged: locked ? null : (value) => onHide(!value),
          ),
      ],
    );
  }
}
