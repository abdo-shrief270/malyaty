import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart'
    show FieldLabel, Loaded, WorkError, WorkTried, isolate, leftWorkMessage, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show FieldProblem, Loading, OfflineNotice, OwnerGuard, RecordRow, isLost, partError;
import '../domain/calendar.dart';
import 'calendar_providers.dart';

/// Opens the addresses for the calendar on a phone.
Future<void> openPhoneFeeds(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const OwnerGuard(child: PhoneFeedScreen())));

/// Addresses that the calendar on a phone reads what is planned from. One is shown when it is made and never again: whoever
/// has it can read the calendar. It is only in this page, as long as the page is open.
class PhoneFeedScreen extends ConsumerStatefulWidget {
  const PhoneFeedScreen({super.key});

  @override
  ConsumerState<PhoneFeedScreen> createState() => _PhoneFeedScreenState();
}

class _PhoneFeedScreenState extends ConsumerState<PhoneFeedScreen> {
  final _name = TextEditingController();

  /// The name of the app, until somebody writes another one.
  String? _firstName;
  var _include = {...FeedPart.values};
  bool _amounts = false;
  bool _busy = false;
  Object? _error;

  /// The name of one that may have been made and that nobody can see any more. Said until another one is there.
  String? _lost;
  MadeFeed? _made;

  /// The one that is being switched off.
  String? _ending;

  static const _maxName = 100;

  bool get _isTouched => _name.text != _firstName || _include.length != FeedPart.values.length || _amounts;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_firstName == null) _name.text = _firstName = context.t('app.name');
  }

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  void _change(String field, void Function() change) => setState(() {
    change();
    _error = withoutFields(_error, {field});
  });

  void _toTheTop() {
    final scroll = PrimaryScrollController.maybeOf(context);
    if (scroll?.hasClients ?? false) {
      unawaited(scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
    }
  }

  Future<void> _make() async {
    if (_busy) return;
    final name = _name.text.trim();
    final problems = {
      if (name.isEmpty) 'name': context.t('calendar.phone.missing_name'),
      if (_include.isEmpty) 'include': context.t('calendar.phone.missing_include'),
    };
    if (problems.isNotEmpty) {
      setState(() => _error = localValidation(problems));
      return _toTheTop();
    }
    FocusScope.of(context).unfocus();
    setState(() {
      _busy = true;
      _error = null;
    });
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      final made = await ref
          .read(feedChangesProvider.notifier)
          .make(name: name, include: [...FeedPart.values.where(_include.contains)], showsAmounts: _amounts);
      if (!mounted || !isPageOpen(context)) {
        if (isHere()) messages.say(messages.strings.t('calendar.phone.left', {'name': isolate(name)}));
        return;
      }
      setState(() {
        _busy = false;
        _lost = null;
        _made = made;
      });
      _toTheTop();
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(
            isLost(failure)
                ? messages.strings.t('calendar.phone.left_lost', {'name': isolate(name)})
                : leftWorkMessage(messages.strings, failure, tried: WorkTried.save),
          );
        }
        return;
      }
      // The list is asked for again by itself: it knows whether there is a new one.
      setState(() {
        _busy = false;
        isLost(failure) ? _lost = name : _error = failure;
      });
      if (isLost(failure) || failure is ValidationFailure) _toTheTop();
    }
  }

  Future<void> _open(Uri address) async {
    final messages = LateMessages(context);
    if (!await ref.read(calendarAppProvider).follow(address)) {
      messages.say(messages.strings.t('calendar.phone.ready.not_opened'));
    }
  }

  Future<void> _copy(Uri address) async {
    final messages = LateMessages(context);
    try {
      await Clipboard.setData(ClipboardData(text: '$address'));
      messages.say(messages.strings.t('calendar.phone.ready.copied'));
    } on PlatformException {
      messages.say(messages.strings.t('calendar.phone.ready.not_copied'));
    }
  }

  /// The address is gone from here, and the form is as at first.
  void _finish() {
    setState(() {
      _made = null;
      _name.text = _firstName!;
      _include = {...FeedPart.values};
      _amounts = false;
      _error = null;
    });
    _toTheTop();
  }

  Future<void> _end(CalendarFeed feed) async {
    final isSure = await showAppConfirm(
      context,
      title: context.t('calendar.phone.revoke_title', {'name': isolate(feed.name)}),
      message: context.t('calendar.phone.revoke_text'),
      confirmLabel: context.t('calendar.phone.revoke'),
      danger: true,
    );
    if (!isSure || !mounted || _ending != null) return;
    setState(() => _ending = feed.id);
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    String said;
    try {
      try {
        await ref.read(feedChangesProvider.notifier).delete(feed.id);
      } on ApiFailure catch (failure) {
        if (!isLost(failure) || !isHere() || !mounted) rethrow;
        // The answer was lost: the list knows whether it is gone.
        if (!await ref.read(feedsLoaderProvider.notifier).refresh() || !mounted || !isHere()) rethrow;
        final left = ref.read(feedsProvider).value;
        if (left == null || left.value.any((one) => one.id == feed.id)) rethrow;
      }
      said = messages.strings.t('calendar.phone.revoked');
      if (mounted && _made?.feed.id == feed.id) _finish();
    } on UnauthenticatedFailure {
      return;
    } on ApiFailure catch (failure) {
      said = leftWorkMessage(messages.strings, failure);
    }
    if (mounted) setState(() => _ending = null);
    if (isHere()) messages.say(said);
  }

  @override
  Widget build(BuildContext context) {
    if (!ref.watch(canProvider('calendar.view'))) {
      return AppPage(
        title: context.t('calendar.phone.title'),
        children: [EmptyState(message: context.t('error.forbidden'))],
      );
    }
    final made = _made;
    final canMake = ref.watch(canProvider('calendar.create'));
    return LeaveGuard(
      unsaved: made == null && canMake && _isTouched,
      saving: _busy,
      savingMessage: context.t('calendar.phone.leaving'),
      child: AppPage(
        title: context.t('calendar.phone.title'),
        bottom: made != null
            ? AppButton(
                key: const Key('feed-done'),
                label: context.t('calendar.phone.ready.done'),
                kind: AppButtonKind.secondary,
                onPressed: _finish,
              )
            : canMake
            ? Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  WorkError(_error, fields: const ['name', 'include'], tried: WorkTried.save),
                  AppButton(
                    key: const Key('feed-make'),
                    label: context.t('calendar.phone.make'),
                    icon: LucideIcons.calendarPlus,
                    loading: _busy,
                    onPressed: _busy ? null : _make,
                  ),
                ],
              )
            : null,
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (_lost case final name?) ...[
                NoticeCard(
                  key: const Key('feed-lost'),
                  message: context.t('calendar.phone.lost', {'name': isolate(name)}),
                ),
                const SectionGap(),
              ],
              if (made != null)
                _Ready(
                  made.address,
                  onOpen: () => unawaited(_open(made.address)),
                  onCopy: () => unawaited(_copy(made.address)),
                )
              else ...[
                Text(context.t('calendar.phone.text'), style: AppText.body.copyWith(color: AppColors.muted)),
                if (canMake) ...[const SectionGap(), ..._form(context)],
              ],
              const SectionGap(),
              _Feeds(ending: _ending, onEnd: _end),
            ],
          ),
        ],
      ),
    );
  }

  List<Widget> _form(BuildContext context) => [
    AppTextField(
      key: const Key('feed-name'),
      controller: _name,
      label: context.t('calendar.phone.name'),
      maxLength: _maxName,
      textInputAction: TextInputAction.done,
      error: partError(_error, 'name'),
      onChanged: (_) => _change('name', () {}),
    ),
    const SectionGap(),
    FieldLabel(context.t('calendar.phone.include')),
    AppListCard(
      children: [
        for (final part in FeedPart.values)
          AppSwitchRow(
            key: ValueKey('feed-${part.word}'),
            title: context.t('calendar.phone.${part.word}'),
            value: _include.contains(part),
            onChanged: (isOn) => _change('include', () => isOn ? _include.add(part) : _include.remove(part)),
          ),
      ],
    ),
    FieldProblem(partError(_error, 'include')),
    const SectionGap(),
    AppListCard(
      children: [
        AppSwitchRow(
          key: const Key('feed-amounts'),
          title: context.t('calendar.phone.amounts'),
          caption: context.t('calendar.phone.amounts_why'),
          value: _amounts,
          onChanged: (isOn) => _change('shows_amounts', () => _amounts = isOn),
        ),
      ],
    ),
  ];
}

/// The address, this once.
class _Ready extends StatelessWidget {
  const _Ready(this.address, {required this.onOpen, required this.onCopy});

  final Uri address;
  final VoidCallback onOpen;
  final VoidCallback onCopy;

  @override
  Widget build(BuildContext context) => Semantics(
    liveRegion: true,
    child: AppCard(
      key: const Key('feed-ready'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SectionTitle(title: context.t('calendar.phone.ready.title')),
          const SizedBox(height: AppSpacing.xs),
          Text(context.t('calendar.phone.ready.text'), style: AppText.body.copyWith(color: AppColors.muted)),
          const SizedBox(height: AppSpacing.lg),
          Text(context.t('calendar.phone.ready.label'), style: AppText.caption),
          const SizedBox(height: AppSpacing.xs),
          Container(
            padding: const EdgeInsetsDirectional.all(AppSpacing.md),
            decoration: BoxDecoration(color: AppColors.ground, borderRadius: BorderRadius.circular(AppRadius.field)),
            // Somebody can also select it by hand.
            child: SelectableText(
              '$address',
              key: const Key('feed-address'),
              textDirection: TextDirection.ltr,
              style: AppText.body,
            ),
          ),
          const SizedBox(height: AppSpacing.lg),
          AppButton(
            key: const Key('feed-open'),
            label: context.t('calendar.phone.ready.open'),
            icon: LucideIcons.calendarPlus,
            onPressed: onOpen,
          ),
          const SizedBox(height: AppSpacing.sm),
          AppButton(
            key: const Key('feed-copy'),
            label: context.t('calendar.phone.ready.copy'),
            icon: LucideIcons.copy,
            kind: AppButtonKind.secondary,
            onPressed: onCopy,
          ),
          const SizedBox(height: AppSpacing.md),
          Text(context.t('calendar.phone.ready.how'), style: AppText.caption),
        ],
      ),
    ),
  );
}

/// The ones the member made, each with the way to switch it off.
class _Feeds extends ConsumerWidget {
  const _Feeds({required this.ending, required this.onEnd});

  final String? ending;
  final void Function(CalendarFeed feed) onEnd;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    void retry() => ref.invalidate(feedsLoaderProvider);
    return Column(
      key: const Key('feeds'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('calendar.phone.list')),
        const SizedBox(height: AppSpacing.sm),
        Loading<Loaded<List<CalendarFeed>>>(
          value: ref.watch(feedsProvider),
          rows: 1,
          onRetry: retry,
          builder: (context, answer) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (answer.stale) OfflineNotice(onRetry: retry),
              if (answer.value.isEmpty)
                Text(
                  context.t('calendar.phone.none'),
                  key: const Key('no-feeds'),
                  style: AppText.body.copyWith(color: AppColors.muted),
                )
              else ...[
                AppListCard(children: [for (final feed in answer.value) _row(context, feed)]),
                const SizedBox(height: AppSpacing.sm),
                Text(context.t('calendar.phone.password'), style: AppText.caption),
              ],
            ],
          ),
        ),
      ],
    );
  }

  Widget _row(BuildContext context, CalendarFeed feed) {
    final about = [
      feed.include
          .map((part) => context.t('calendar.phone.short.${part.word}'))
          .join(context.t('common.list_separator')),
      context.t(feed.showsAmounts ? 'calendar.phone.with_amounts' : 'calendar.phone.without_amounts'),
      if (feed.createdAt case final day?)
        context.t('calendar.phone.made', {'date': formatDay(context.strings, day.toLocal())}),
    ].where((part) => part.isNotEmpty).join(' · ');
    return RecordRow(
      key: ValueKey('feed-row-${feed.id}'),
      title: feed.name,
      lines: [Text(about, style: AppText.caption)],
      trailing: feed.canDelete
          ? Semantics(
              label: context.t('calendar.phone.revoke_of', {'name': isolate(feed.name)}),
              button: true,
              excludeSemantics: true,
              onTap: ending == null ? () => onEnd(feed) : null,
              child: AppButton(
                key: ValueKey('feed-end-${feed.id}'),
                label: context.t('calendar.phone.revoke'),
                kind: AppButtonKind.secondary,
                expand: false,
                loading: ending == feed.id,
                onPressed: ending == null ? () => onEnd(feed) : null,
              ),
            )
          : null,
    );
  }
}
