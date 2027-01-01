import 'package:flutter/foundation.dart';
import 'package:flutter/semantics.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/api/json.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import '../auth/confirm_email_screen.dart';
import '../feature.dart';
import '../settings/features_screen.dart';
import '../settings/module_names.dart';
import '../workspace/workspace_switcher.dart';
import 'shell_nav.dart';

/// The home screen. The layout is fixed (design system §7): header, hero, stat tiles, action tiles, lists. The
/// content is what `GET /me/capabilities` gives for the workspace: its `widgets` and `quick_actions`, each drawn by
/// the feature that registered the key. With no feature module switched on yet, it says so in one sentence.
class HomeScreen extends ConsumerWidget {
  const HomeScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final capabilities = ref.watch(capabilitiesProvider);
    final user = ref.watch(currentUserProvider);

    return Scaffold(
      body: SafeArea(
        bottom: false,
        child: RefreshIndicator(
          onRefresh: () async {
            // The user too: "Confirm your email" goes away once it is confirmed.
            final user = ref.read(sessionProvider.notifier).refreshQuietly();
            try {
              await ref.read(workspacesLoaderProvider.notifier).refresh();
              await ref.read(capabilitiesLoaderProvider.notifier).refresh();
            } on Exception {
              // The error state on the screen says what went wrong.
            }
            await user;
          },
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsetsDirectional.fromSTEB(
              AppSpacing.gutter,
              AppSpacing.lg,
              AppSpacing.gutter,
              AppSpacing.xl,
            ),
            children: [
              const _HomeHeader(),
              if (user != null && !user.emailVerified) ...[
                const SectionGap(),
                NoticeCard(
                  icon: LucideIcons.mail,
                  message: context.t('home.confirm_email'),
                  actionLabel: context.t('home.confirm_email_action'),
                  onAction: () =>
                      Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const ConfirmEmailScreen())),
                ),
              ],
              const SectionGap(),
              AsyncBody<Capabilities?>(
                value: capabilities,
                onRetry: () => ref.invalidate(capabilitiesLoaderProvider),
                loading: const _HomeSkeleton(),
                builder: (context, data) => data == null ? const SizedBox.shrink() : _HomeContent(capabilities: data),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Greeting in `muted`, the workspace switcher under it, then the features' buttons and the "hide balances" eye.
class _HomeHeader extends ConsumerWidget {
  const _HomeHeader();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(currentUserProvider);
    final workspace = ref.watch(currentWorkspaceProvider);
    final capabilities = ref.watch(capabilitiesProvider).value;
    final actions = ref.watch(featuresProvider).headerActions((key) => capabilities?.can(key) ?? false);
    return Row(
      crossAxisAlignment: CrossAxisAlignment.center,
      children: [
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                context.t('home.greeting', {'name': user?.firstName ?? ''}).trim(),
                style: AppText.body.copyWith(color: AppColors.muted),
              ),
              Semantics(
                button: true,
                hint: context.t('workspace.switch'),
                child: InkWell(
                  key: const Key('workspace-switcher'),
                  borderRadius: BorderRadius.circular(AppRadius.field),
                  onTap: () => showWorkspaceSwitcher(context),
                  child: ConstrainedBox(
                    constraints: const BoxConstraints(minHeight: AppSpacing.touch),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Flexible(
                          child: Text(
                            workspace?.name ?? context.t('workspace.none'),
                            style: AppText.workspaceName,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                        const SizedBox(width: AppSpacing.sm),
                        const Icon(LucideIcons.chevronDown, size: 20, color: AppColors.muted),
                      ],
                    ),
                  ),
                ),
              ),
            ],
          ),
        ),
        const SizedBox(width: AppSpacing.md),
        for (final action in actions) ...[_HeaderButton(action: action), const SizedBox(width: AppSpacing.sm)],
        const BalanceToggleButton(),
      ],
    );
  }
}

/// A feature's button in the header, with its count.
class _HeaderButton extends ConsumerWidget {
  const _HeaderButton({required this.action});

  final HeaderAction action;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final count = action.count?.call(ref) ?? 0;
    return Badge(
      isLabelVisible: count > 0,
      label: Text(count > 99 ? '99+' : '$count'),
      child: AppIconButton(
        key: ValueKey('header-action-${action.key}'),
        icon: action.icon,
        label: context.t(action.labelKey),
        onPressed: () => action.onSelected(context, ref),
      ),
    );
  }
}

class _HomeContent extends ConsumerWidget {
  const _HomeContent({required this.capabilities});

  final Capabilities capabilities;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final features = ref.watch(featuresProvider);
    final sections = buildHomeLayout(capabilities, features);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (capabilities.fromCache) ...[
          NoticeCard(icon: LucideIcons.wifiOff, message: context.t('home.offline')),
          const SectionGap(),
        ],
        if (sections.isEmpty)
          EmptyState(
            message: context.t('home.empty'),
            // The features page needs the right to see it; without it the sentence stands alone.
            actionLabel: capabilities.can('entitlements.view') ? context.t('home.empty_action') : null,
            actionIcon: LucideIcons.layoutGrid,
            onAction: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const FeaturesScreen())),
          ),
        for (var i = 0; i < sections.length; i++) ...[
          if (i > 0) const SectionGap(),
          switch (sections[i]) {
            // One that has nothing beside it takes the whole row.
            HomeWidgetRow(entries: final entries && [_]) => KeyedSubtree(
              key: ValueKey('home-widget-${entries.first.key}'),
              child: features.homeWidget(entries.first.key)!(context, entries.first),
            ),
            HomeWidgetRow(:final entries) => Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                for (var j = 0; j < 2; j++) ...[
                  if (j > 0) const SizedBox(width: AppSpacing.md),
                  Expanded(
                    child: j < entries.length
                        ? KeyedSubtree(
                            key: ValueKey('home-widget-${entries[j].key}'),
                            child: features.homeWidget(entries[j].key)!(context, entries[j]),
                          )
                        : const SizedBox.shrink(),
                  ),
                ],
              ],
            ),
            HomeQuickActions(:final keys) => _QuickActions(keys: keys),
          },
        ],
        // Also with everything hidden: it is the way back.
        const SectionGap(),
        Center(
          child: AppButton(
            key: const Key('home-arrange'),
            label: context.t('home.arrange'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.arrowUpDown,
            expand: false,
            onPressed: () =>
                Navigator.of(context)
                    .push(MaterialPageRoute<void>(fullscreenDialog: true, builder: (_) => const ArrangeHomeScreen())),
          ),
        ),
      ],
    );
  }
}

/// The action tiles: three per row, the very first one `primary`.
class _QuickActions extends ConsumerWidget {
  const _QuickActions({required this.keys});

  final List<String> keys;

  static const _perRow = 3;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final features = ref.watch(featuresProvider);
    return Column(
      children: [
        for (var start = 0; start < keys.length; start += _perRow) ...[
          if (start > 0) const SizedBox(height: AppSpacing.md),
          IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                for (var i = start; i < start + _perRow && i < keys.length; i++) ...[
                  if (i > start) const SizedBox(width: AppSpacing.md),
                  Expanded(
                    child: Builder(
                      builder: (context) {
                        final action = features.quickAction(keys[i])!;
                        return ActionTile(
                          key: ValueKey('quick-action-${keys[i]}'),
                          icon: action.icon,
                          label: context.t(action.labelKey),
                          primary: i == 0,
                          onPressed: () => action.onSelected(context, ref),
                        );
                      },
                    ),
                  ),
                ],
              ],
            ),
          ),
        ],
      ],
    );
  }
}

/// The shape of a home screen while the capabilities load: a hero, two stat tiles, three action tiles.
class _HomeSkeleton extends StatelessWidget {
  const _HomeSkeleton();

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: context.t('common.loading'),
      child: const Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SkeletonBlock(height: 20, width: 120),
          SizedBox(height: AppSpacing.md),
          SkeletonBlock(height: 64, width: 220),
          SizedBox(height: AppSpacing.section),
          Row(
            children: [
              Expanded(child: SkeletonBlock(height: 64)),
              SizedBox(width: AppSpacing.md),
              Expanded(child: SkeletonBlock(height: 64)),
            ],
          ),
          SizedBox(height: AppSpacing.section),
          Row(
            children: [
              Expanded(
                child: SkeletonBlock(height: AppSpacing.actionTileMinHeight, radius: AppRadius.tile),
              ),
              SizedBox(width: AppSpacing.md),
              Expanded(
                child: SkeletonBlock(height: AppSpacing.actionTileMinHeight, radius: AppRadius.tile),
              ),
              SizedBox(width: AppSpacing.md),
              Expanded(
                child: SkeletonBlock(height: AppSpacing.actionTileMinHeight, radius: AppRadius.tile),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

// ---------------------------------------------------------------------------------------------------------------
// Arranging it

/// What a widget is called where the home screen is arranged: the string `home.widget.<key>` of its feature.
String homeWidgetName(AppStrings strings, String key) => strings.maybe('home.widget.$key') ?? moduleName(strings, key);

/// The keys of all widgets that have a place, in order: the ones the member ordered, the others that are [offered]
/// after them as the API does it, and the hidden ones that have no place yet.
List<String> _places(Json prefs, List<String> offered) {
  final layout = asJson(prefs['dashboard_layout']);
  return <String>{...asStringList(layout['order']), ...offered, ...asStringList(layout['hidden'])}.toList();
}

/// [prefs] with the widgets [rows] in that order and [hidden] ones among them taken off. Everything else stays as it is:
/// the other preferences, and in the layout the widgets that this app cannot draw or that are not offered, each in its
/// place. The [hero] is hidden or shown like them and keeps its place too. When none has moved, the order stays as it was too, so that a widget that comes later is put where the API wants
/// it. Only one that is shown again is named, to stand where it stood in the list.
@visibleForTesting
Json arrangedPrefs(
  Json prefs, {
  required List<String> offered,
  required List<String> rows,
  required Set<String> hidden,
  String? hero,
}) {
  bool isShown(String key) => key == hero || rows.contains(key);
  final layout = asJson(prefs['dashboard_layout']);
  final order = asStringList(layout['order']);
  final before = asStringList(layout['hidden']);
  var next = 0;
  final places = <String>{..._places(prefs, offered), ...rows}.toList();
  final arranged = [for (final key in places) rows.contains(key) ? rows[next++] : key];
  final comesBack = rows.any((key) => !hidden.contains(key) && before.contains(key) && !order.contains(key));
  return {
    ...prefs,
    'dashboard_layout': {
      ...layout,
      'order': comesBack || !listEquals(arranged, places) ? arranged : order,
      'hidden': [
        ...before.where((key) => !isShown(key) || hidden.contains(key)),
        ...[?hero, ...rows].where((key) => hidden.contains(key) && !before.contains(key)),
      ],
    },
  };
}

/// [prefs] without an order of their own: the API's is used again. What is hidden stays hidden.
Json _standardPrefs(Json prefs) => {
  ...prefs,
  'dashboard_layout': {...asJson(prefs['dashboard_layout']), 'order': <String>[]},
};

/// Puts the member's own home screen in another order, and hides or shows what is on it (`dashboard_layout` in
/// `PUT /me/ui-prefs`). The hidden widgets are not in the capabilities: they come from the preferences, which are read
/// again right before they are saved, because the PUT replaces all of them.
class ArrangeHomeScreen extends ConsumerStatefulWidget {
  const ArrangeHomeScreen({super.key});

  @override
  ConsumerState<ArrangeHomeScreen> createState() => _ArrangeHomeScreenState();
}

class _ArrangeHomeScreenState extends ConsumerState<ArrangeHomeScreen> {
  static const _path = '/me/ui-prefs';

  late final String _owner;
  Object? _loadError;

  /// The keys on the screen in order, or null while they load, and the hidden ones among them. The home screen always opens
  /// with [_hero], so that one is not in the order.
  List<String>? _rows;
  String? _hero;
  Set<String> _hidden = {};

  /// How it was when the page opened.
  List<String> _rowsBefore = const [];
  Set<String> _hiddenBefore = const {};
  bool _hasOwnOrder = false;

  /// The answer to a save was lost: how it was before says nothing any more, and even that has to be saved again.
  bool _isUnsure = false;

  bool _busy = false;
  String? _problem;

  /// Who the preferences belong to: a user in one workspace.
  static String _ownerIn(ProviderContainer container) => CapabilitiesLoader.owner(
    container.read(currentUserProvider)?.id ?? '',
    container.read(currentWorkspaceIdProvider),
  );

  static List<String> _offeredIn(ProviderContainer container) => [
    for (final entry in container.read(capabilitiesProvider).value?.widgets ?? const <WidgetEntry>[]) entry.key,
  ];

  @override
  void initState() {
    super.initState();
    _owner = _ownerIn(ProviderScope.containerOf(context, listen: false));
    _load();
  }

  /// What was hidden or shown on the page and is not saved yet stays that way.
  Future<void> _load() async {
    final container = ProviderScope.containerOf(context, listen: false);
    try {
      final prefs = asJson((await ref.read(apiClientProvider).get(_path))['data']);
      if (!mounted || _ownerIn(container) != _owner) return;
      final layout = asJson(prefs['dashboard_layout']);
      final offered = _offeredIn(container);
      final hidden = asStringList(layout['hidden']);
      final features = ref.read(featuresProvider);
      final all = [
        for (final key in _places(prefs, offered))
          if (features.homeWidget(key) != null && (offered.contains(key) || hidden.contains(key))) key,
      ];
      final rows = [...all.where((key) => key != features.hero)];
      final known = {?_hero, ...?_rows};
      setState(() {
        _loadError = null;
        _busy = false;
        _isUnsure = false;
        _rows = _rowsBefore = rows;
        _hero = all.contains(features.hero) ? features.hero : null;
        _hiddenBefore = {...hidden.where(all.contains)};
        _hidden = {...all.where((key) => (known.contains(key) ? _hidden : _hiddenBefore).contains(key))};
        _hasOwnOrder = asStringList(layout['order']).isNotEmpty;
      });
    } on ApiFailure catch (failure) {
      if (!mounted) return;
      setState(() {
        _loadError = failure;
        _busy = false;
      });
    }
  }

  bool get _isMoved => !listEquals(_rows, _rowsBefore);
  bool get _isChanged => _isUnsure || _isMoved || !setEquals(_hidden, _hiddenBefore);

  void _move(String key, int by) {
    final rows = [..._rows!];
    final from = rows.indexOf(key);
    final to = from + by;
    if (to < 0 || to >= rows.length) return;
    rows.insert(to, rows.removeAt(from));
    setState(() {
      _rows = rows;
      _problem = null;
    });
    // The rows change places without a word: a screen reader hears where it went.
    final strings = context.strings;
    SemanticsService.sendAnnouncement(
      View.of(context),
      strings.t('home.arrange.place', {'name': homeWidgetName(strings, key), 'place': to + 1, 'count': rows.length}),
      Directionality.of(context),
    );
  }

  void _turn(String key) => setState(() {
    _hidden = _hidden.contains(key) ? ({..._hidden}..remove(key)) : {..._hidden, key};
    _problem = null;
  });

  /// Reads the preferences of now and saves what [change] makes of them. True when the API has them and this is still the
  /// same workspace; a failure is said.
  Future<bool> _write(
    LateMessages messages,
    ProviderContainer container,
    Json Function(Json prefs, List<String> offered) change,
  ) async {
    setState(() {
      _busy = true;
      _problem = null;
    });
    final api = ref.read(apiClientProvider);
    // What is arranged here is never sent to another workspace.
    bool isHere() => _ownerIn(container) == _owner;
    var isSent = false;
    try {
      final prefs = asJson((await api.get(_path))['data']);
      if (!isHere()) return false;
      isSent = true;
      await api.put(_path, body: change(prefs, _offeredIn(container)));
      return isHere();
    } on ApiFailure catch (failure) {
      if (!isHere()) return false;
      // The answer to the PUT was lost: it may have been saved, and the home screen shows what is true.
      final isLost = isSent && (failure is NetworkFailure || failure is ServerFailure);
      if (isLost) container.invalidate(capabilitiesLoaderProvider);
      final problem = isLost
          ? messages.strings.t('home.arrange.maybe')
          : messages.strings.t('home.arrange.failed', {'reason': failureMessage(messages.strings, failure)});
      if (mounted) {
        setState(() {
          _busy = false;
          _isUnsure = _isUnsure || isLost;
          _problem = problem;
        });
      } else {
        messages.say(problem);
      }
      return false;
    }
  }

  Future<void> _save() async {
    if (!_isChanged) return closePage<void>(context);
    // The answer may come after the page was left.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final (rows, hidden, hero) = (_rows!, _hidden, _hero);
    final isSaved = await _write(
      messages,
      container,
      (prefs, offered) => arrangedPrefs(prefs, offered: offered, rows: rows, hidden: hidden, hero: hero),
    );
    if (!isSaved) return;
    container.invalidate(capabilitiesLoaderProvider);
    messages.say(messages.strings.t('common.saved'));
    if (mounted) closePage<void>(context);
  }

  /// The API alone knows its order, so it is saved at once and then shown. The page stays open: what was hidden or shown
  /// meanwhile still waits for "Save".
  Future<void> _useStandard() async {
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    if (!await _write(messages, container, (prefs, _) => _standardPrefs(prefs))) return;
    messages.say(messages.strings.t('home.arrange.standard_done'));
    container.invalidate(capabilitiesLoaderProvider);
    if (!mounted) return;
    try {
      await container.read(capabilitiesLoaderProvider.future);
    } on ApiFailure {
      // The home screen says it.
    }
    if (mounted) await _load();
  }

  @override
  Widget build(BuildContext context) {
    // Another workspace has another home screen.
    ref.listen(currentWorkspaceIdProvider, (before, now) {
      if (before != now) Navigator.of(context).popUntil((route) => route.isFirst);
    });
    final rows = _rows;
    final hero = _hero;
    final problem = _problem;
    return LeaveGuard(
      unsaved: _isChanged,
      saving: _busy,
      child: AppPage(
        title: context.t('home.arrange.title'),
        bottom: rows == null || (rows.isEmpty && hero == null) || _loadError != null
            ? null
            : Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (problem != null)
                    Padding(
                      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
                      child: Semantics(
                        liveRegion: true,
                        child: Text(
                          problem,
                          key: const Key('form-error'),
                          style: AppText.body.copyWith(color: AppColors.danger),
                        ),
                      ),
                    ),
                  AppButton(
                    key: const Key('arrange-save'),
                    label: context.t('common.save'),
                    loading: _busy,
                    onPressed: _save,
                  ),
                ],
              ),
        children: [
          if (_loadError case final error?)
            ErrorState.of(
              context,
              error,
              onRetry: () {
                setState(() {
                  _loadError = null;
                  _busy = _rows != null;
                });
                _load();
              },
            )
          else if (rows == null)
            const LoadingBlocks(rows: 4, rowHeight: 112)
          else if (rows.isEmpty && hero == null)
            EmptyState(message: context.t('home.arrange.empty'))
          else ...[
            Text(context.t('home.arrange.only_you'), style: AppText.body.copyWith(color: AppColors.muted)),
            const SectionGap(),
            if (hero != null)
              _ArrangeRow(
                key: ValueKey('arrange-$hero'),
                id: hero,
                isHidden: _hidden.contains(hero),
                onUp: null,
                onDown: null,
                onTurn: _busy ? null : () => _turn(hero),
              ),
            for (final (index, key) in rows.indexed)
              _ArrangeRow(
                // The button that was used keeps the focus: the row moves with its key.
                key: ValueKey('arrange-$key'),
                id: key,
                isHidden: _hidden.contains(key),
                onUp: _busy || index == 0 ? null : () => _move(key, -1),
                onDown: _busy || index == rows.length - 1 ? null : () => _move(key, 1),
                onTurn: _busy ? null : () => _turn(key),
              ),
            if (_hasOwnOrder || _isMoved)
              AppButton(
                key: const Key('arrange-standard'),
                label: context.t('home.arrange.standard'),
                kind: AppButtonKind.text,
                icon: LucideIcons.rotateCcw,
                onPressed: _busy ? null : _useStandard,
              ),
          ],
        ],
      ),
    );
  }
}

/// One widget: its name, whether it is hidden, and what can be done with it. A null callback shows the button disabled.
class _ArrangeRow extends StatelessWidget {
  const _ArrangeRow({
    super.key,
    required this.id,
    required this.isHidden,
    required this.onUp,
    required this.onDown,
    required this.onTurn,
  });

  final String id;
  final bool isHidden;
  final VoidCallback? onUp;
  final VoidCallback? onDown;
  final VoidCallback? onTurn;

  @override
  Widget build(BuildContext context) {
    final name = homeWidgetName(context.strings, id);
    // Each button says for a screen reader what it is about: the same three stand in every row.
    Widget button(String action, IconData icon, VoidCallback? onPressed) => Semantics(
      container: true,
      button: true,
      enabled: onPressed != null,
      label: context.t('home.arrange.one', {'action': context.t('home.arrange.$action'), 'name': name}),
      onTap: onPressed,
      excludeSemantics: true,
      child: TextButton.icon(
        key: ValueKey('arrange-$action-$id'),
        onPressed: onPressed,
        icon: Icon(icon, size: 18),
        label: Text(context.t('home.arrange.$action'), style: AppText.status),
      ),
    );
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
      child: Material(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.tile),
        clipBehavior: Clip.antiAlias,
        child: Padding(
          padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.sm, AppSpacing.md, AppSpacing.sm, AppSpacing.xs),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Padding(
                padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.md),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(name, style: isHidden ? AppText.rowTitle.copyWith(color: AppColors.muted) : AppText.rowTitle),
                    if (isHidden) StatusText(context.t('home.arrange.hidden'), color: AppColors.muted),
                  ],
                ),
              ),
              Wrap(
                children: [
                  button('up', LucideIcons.arrowUp, onUp),
                  button('down', LucideIcons.arrowDown, onDown),
                  button(isHidden ? 'show' : 'hide', isHidden ? LucideIcons.eye : LucideIcons.eyeOff, onTurn),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}
