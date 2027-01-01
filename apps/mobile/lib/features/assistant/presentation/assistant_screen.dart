import 'dart:async';
import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../ai/ai_feature.dart';
import '../../transactions/transactions_feature.dart' show OwnerGuard, addTransaction;
import '../data/assistant_api.dart';
import '../domain/chat_photo.dart';
import '../domain/conversation.dart';
import 'assistant_box.dart';
import 'assistant_providers.dart';
import 'card_view.dart';
import 'chat.dart';
import 'chats_screen.dart';
import 'report.dart';

/// Opens a new chat that begins with [first].
Future<void> openAssistant(BuildContext context, Outgoing first) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: AssistantScreen(first: first)),
  ),
);

/// The `assistant` entry of the navigation: the chat with Claude (docs/01-architecture.md section 15). It answers from the
/// member's own data and prepares what they ask for; each card is saved by the API, for a tap, with the member's rights.
/// What Claude writes is shown as plain text.
class AssistantScreen extends ConsumerWidget {
  const AssistantScreen({super.key, this.first});

  final Outgoing? first;

  // Another workspace starts anew.
  @override
  Widget build(BuildContext context, WidgetRef ref) =>
      _Assistant(key: ValueKey(ref.watch(assistantOwnerProvider)), first: first);
}

class _Assistant extends ConsumerStatefulWidget {
  const _Assistant({super.key, this.first});

  final Outgoing? first;

  @override
  ConsumerState<_Assistant> createState() => _AssistantState();
}

class _AssistantState extends ConsumerState<_Assistant> with InFront {
  final _draft = Draft();
  final _focus = FocusNode();
  final _scroll = ScrollController();
  late final Chat _chat;

  /// Not sent yet, because the member has not agreed.
  Outgoing? _held;

  /// "Not now" in a tab, which cannot be closed.
  bool _isRefused = false;

  @override
  void initState() {
    super.initState();
    _held = widget.first;
    _chat = Chat(
      ref.read(assistantApiProvider),
      onConsentNeeded: ref.read(claudeLoaderProvider.notifier).forget,
      onRecordsChanged: ref.read(recordsChangedProvider),
    )..addListener(() => setState(() {}));
    ref.listenManual(claudeProvider, (before, now) {
      final hasAgreed = now.value?.hasAgreed ?? false;
      // Taking it back deletes the chats.
      if ((before?.value?.hasAgreed ?? false) && !hasAgreed) _chat.clear();
      if (hasAgreed) _isRefused = false;
      if (hasAgreed && _held != null) unawaited(Future.microtask(_sendHeld));
    }, fireImmediately: true);
  }

  @override
  void dispose() {
    _chat.dispose();
    _draft.dispose();
    _focus.dispose();
    _scroll.dispose();
    super.dispose();
  }

  @override
  void onInFront(bool isInFront) => _chat.isWatched = isInFront;

  bool get _hasAgreed => ref.read(claudeProvider).value?.hasAgreed ?? false;

  Future<void> _sendHeld() async {
    final what = _held;
    if (!mounted || what == null) return;
    _held = null;
    await _send(what);
  }

  Future<void> _send(Outgoing what) async {
    if (_scroll.hasClients) _scroll.jumpTo(0);
    final isSent = await _chat.send(what);
    if (isSent || !mounted) return;
    if (!_hasAgreed) {
      setState(() => _held = what);
    } else if (_draft.isEmpty) {
      // Whatever was typed meanwhile is worth more than what was not sent.
      _draft.put(what);
    }
  }

  /// Sends again what Claude could not answer.
  Future<void> _askAgain() async {
    final mine = _chat.chat?.messages.where((message) => message.isMine).lastOrNull;
    if (mine == null) return;
    try {
      final photo = mine.hasPhoto ? ChatPhoto(await _chat.photo(mine.id)) : null;
      if (mounted) await _send((text: mine.content, photo: photo));
    } on ApiFailure catch (failure) {
      if (mounted) showAppMessage(context, failureMessage(context.strings, failure));
    }
  }

  void _startNew() {
    _chat.clear();
    // The box may not be there yet: the chat was full, or could not be loaded.
    WidgetsBinding.instance.addPostFrameCallback((_) => mounted ? _focus.requestFocus() : null);
  }

  Future<void> _openEarlier() async {
    final id = await pickChat(
      context,
      onDeleted: (id) {
        if (mounted && _chat.chat?.id == id) _chat.clear();
      },
    );
    if (id == null || !mounted || id == _chat.chat?.id) return;
    await _chat.open(id);
  }

  void _refuse() {
    if (Navigator.of(context).canPop()) return closePage<void>(context);
    setState(() {
      _held = null;
      _isRefused = true;
    });
  }

  @override
  Widget build(BuildContext context) {
    final claude = ref.watch(claudeProvider);
    final consent = claude.value;
    final hasAgreed = consent?.hasAgreed ?? false;
    final isUsable = (consent?.isAvailable ?? false) && hasAgreed;
    return Scaffold(
      appBar: AppBar(
        title: Text(context.t('assistant.title')),
        actions: [
          if (isUsable) ...[
            IconButton(
              key: const Key('earlier-chats'),
              onPressed: _openEarlier,
              tooltip: context.t('assistant.chats.title'),
              icon: const Icon(LucideIcons.history),
            ),
            IconButton(
              key: const Key('new-chat'),
              onPressed: _startNew,
              tooltip: context.t('assistant.new'),
              icon: const Icon(LucideIcons.plus),
            ),
          ],
          const Padding(
            padding: EdgeInsetsDirectional.only(end: AppSpacing.md),
            child: BalanceToggleButton(),
          ),
        ],
      ),
      body: SafeArea(
        child: switch (consent) {
          null when claude.hasError => _page([
            ErrorState.of(context, claude.error!, onRetry: () => ref.invalidate(claudeLoaderProvider)),
          ]),
          null => _page(const [LoadingBlocks()]),
          _ when !consent.isAvailable => _page([EmptyState(message: context.t('claude.settings.unavailable'))]),
          _ when !hasAgreed => _page(_asking(context)),
          _ => _talk(context),
        },
      ),
    );
  }

  static Widget _page(List<Widget> children) => ListView(
    padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.gutter, AppSpacing.sm, AppSpacing.gutter, AppSpacing.xl),
    children: children,
  );

  List<Widget> _asking(BuildContext context) => _isRefused
      ? [
          EmptyState(
            message: context.t(
              (ref.watch(claudeProvider).value?.agreedBefore ?? false)
                  ? 'claude.consent.again'
                  : 'claude.settings.not_agreed',
            ),
            actionLabel: context.t('assistant.agree_look'),
            actionIcon: LucideIcons.shieldCheck,
            onAction: () => setState(() => _isRefused = false),
          ),
        ]
      : [
          if (_held case final held?) ...[_bubble(held), const SectionGap()],
          ClaudeConsentCard(
            agreeLabel: context.t(_held == null ? 'assistant.agree' : 'assistant.agree_send'),
            refuseLabel: context.t('assistant.not_now'),
            onRefused: _refuse,
          ),
        ];

  static Widget _bubble(Outgoing what) => ClaudeBubble(
    text: what.text,
    photo: switch (what.photo) {
      final photo? => PhotoView(photo.bytes, size: _photoSize),
      null => null,
    },
  );

  static const _photoSize = 160.0;

  Widget _talk(BuildContext context) {
    if (_chat.isLoading) return _page(const [LoadingBlocks()]);
    if (_chat.loadError case final error?) {
      return _page([ErrorState.of(context, error, onRetry: _chat.retry)]);
    }
    final parts = _parts(context);
    return LayoutBuilder(
      builder: (context, space) => Column(
        children: [
          Expanded(
            child: parts.isEmpty
                ? _page([_Starters(onChosen: (text) => _send((text: text, photo: null)))])
                // From its end, which stays in sight.
                : ListView.separated(
                    key: const Key('chat'),
                    controller: _scroll,
                    reverse: true,
                    padding: const EdgeInsetsDirectional.symmetric(
                      horizontal: AppSpacing.gutter,
                      vertical: AppSpacing.md,
                    ),
                    itemCount: parts.length,
                    separatorBuilder: (_, _) => const SizedBox(height: AppSpacing.md),
                    itemBuilder: (_, index) => parts[parts.length - 1 - index],
                  ),
          ),
          if (!_chat.isUsedUp)
            // On a small phone with the keyboard open and large text it scrolls.
            ConstrainedBox(
              constraints: BoxConstraints(maxHeight: space.maxHeight * 0.75),
              child: SingleChildScrollView(
                reverse: true,
                padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.lg, vertical: AppSpacing.sm),
                child: _writing(context),
              ),
            ),
        ],
      ),
    );
  }

  /// The chat from its beginning to its end.
  List<Widget> _parts(BuildContext context) {
    final last = _chat.chat?.last;
    final sending = _chat.sending;
    return [
      for (final message in _chat.chat?.messages ?? const <ChatMessage>[])
        if (message.isMine)
          ClaudeBubble(
            key: ValueKey('message-${message.id}'),
            text: message.content,
            photo: message.hasPhoto ? _SentPhoto(load: () => _chat.photo(message.id), size: _photoSize) : null,
          )
        else ...[
          if (message.content.isNotEmpty)
            Semantics(
              key: ValueKey('answer-${message.id}'),
              liveRegion: message == last,
              child: Text(message.content, style: AppText.body, textDirection: writtenDirection(message.content)),
            ),
          if (message.figure case final figure?) FigureView(figure, key: ValueKey('figure-${message.id}')),
          if (message.content.isNotEmpty)
            ReportAnswer((messageId: message.id, month: null), key: ValueKey('report-${message.id}')),
          for (final action in message.actions)
            KeyedSubtree(
              key: ValueKey('action-${action.id}'),
              child: CardView(
                action: action,
                busy: _chat.deciding == action.id,
                enabled: _chat.deciding == null && !_chat.isThinking && !_chat.isLost,
                failure: _chat.cardFailure(action.id),
                onConfirm: () => _chat.confirm(action),
                onDismiss: () => _chat.dismiss(action),
              ),
            ),
          if (message.status == MessageStatus.failed) _failedAnswer(context, message, isLast: message == last),
          if (message == last && sending == null && message.suggestions.isNotEmpty)
            _Suggestions(message.suggestions, onChosen: (text) => _send((text: text, photo: null))),
        ],
      if (sending != null) _bubble(sending),
      if (_chat.isLost && !_chat.isOver)
        NoticeCard(
          key: const Key('answer-lost'),
          message: context.t('assistant.failed.lost'),
          actionLabel: context.t('assistant.look_again'),
          onAction: _chat.refresh,
        )
      else if (_chat.isThinking)
        ClaudeThinking(text: context.t('assistant.thinking')),
      if (_chat.isUsedUp) _UsedUp(resetsOn: _chat.resetsOn),
    ];
  }

  Widget _failedAnswer(BuildContext context, ChatMessage message, {required bool isLast}) {
    final problem = message.problem ?? AnswerProblem.unavailable;
    final isTooLong = problem == AnswerProblem.tooLong;
    final canGoOn = isLast && !_chat.isThinking && problem != AnswerProblem.refused;
    return NoticeCard(
      key: ValueKey('failed-${message.id}'),
      message: context.t('assistant.failed.${problem.api}'),
      actionLabel: !canGoOn ? null : context.t(isTooLong ? 'assistant.new' : 'common.try_again'),
      onAction: isTooLong ? _startNew : _askAgain,
    );
  }

  Widget _writing(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    spacing: AppSpacing.sm,
    children: [
      if (_chat.failure case final failure?)
        Semantics(
          liveRegion: true,
          child: NoticeCard(
            key: const Key('send-failure'),
            icon: LucideIcons.circleAlert,
            message: failureMessage(context.strings, failure),
            actionLabel: _chat.isOver ? context.t('assistant.new') : null,
            onAction: _startNew,
          ),
        ),
      AssistantBox(
        draft: _draft,
        focusNode: _focus,
        placeholder: context.t(
          (_chat.chat?.hasOpenCard ?? false) ? 'assistant.placeholder_card' : 'assistant.placeholder',
        ),
        label: context.t('assistant.placeholder'),
        pending: _chat.isThinking || _chat.isOver,
        onSend: _send,
      ),
      Text(context.t('assistant.note'), style: AppText.caption, textAlign: TextAlign.center),
    ],
  );
}

/// Before the first message: what this is, and four things to start with.
class _Starters extends ConsumerWidget {
  const _Starters({required this.onChosen});

  final ValueChanged<String> onChosen;

  // What can be spent is asked more often than an account is added.
  static List<String> _keys({required bool looksAhead}) => ['spent', 'food', 'owed', looksAhead ? 'left' : 'account'];

  @override
  Widget build(BuildContext context, WidgetRef ref) => Column(
    key: const Key('assistant-empty'),
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Semantics(header: true, child: Text(context.t('assistant.empty.title'), style: AppText.sectionTitle)),
      const SizedBox(height: AppSpacing.xs),
      Text(context.t('assistant.empty.text'), style: AppText.body.copyWith(color: AppColors.muted)),
      const SectionGap(),
      for (final key in _keys(looksAhead: ref.watch(canProvider('forecast.view'))))
        Padding(
          padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
          child: _Proposal(context.t('assistant.starters.$key'), key: ValueKey('starter-$key'), onChosen: onChosen),
        ),
    ],
  );
}

/// What the member may want to say next.
class _Suggestions extends StatelessWidget {
  const _Suggestions(this.texts, {required this.onChosen});

  final List<String> texts;
  final ValueChanged<String> onChosen;

  @override
  Widget build(BuildContext context) => Wrap(
    key: const Key('suggestions'),
    spacing: AppSpacing.sm,
    runSpacing: AppSpacing.sm,
    children: [for (final text in texts) _Proposal(text, onChosen: onChosen)],
  );
}

/// Words to send with one tap.
class _Proposal extends StatelessWidget {
  const _Proposal(this.text, {super.key, required this.onChosen});

  final String text;
  final ValueChanged<String> onChosen;

  @override
  Widget build(BuildContext context) => FilledButton(
    onPressed: () => onChosen(text),
    style: FilledButton.styleFrom(
      backgroundColor: AppColors.primarySoft,
      foregroundColor: AppColors.primaryStrong,
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.lg, vertical: 10),
    ),
    child: Text(text, textDirection: writtenDirection(text)),
  );
}

/// The plan has no messages left this month. The way by hand stays.
class _UsedUp extends ConsumerWidget {
  const _UsedUp({required this.resetsOn});

  final String? resetsOn;

  @override
  Widget build(BuildContext context, WidgetRef ref) => AppCard(
    key: const Key('used-up'),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Semantics(header: true, child: Text(context.t('assistant.limit.title'), style: AppText.sectionTitle)),
        const SizedBox(height: AppSpacing.sm),
        Text(limitText(context.strings, resetsOn), style: AppText.body.copyWith(color: AppColors.muted)),
        if (ref.watch(canProvider('transactions.create'))) ...[
          const SizedBox(height: AppSpacing.lg),
          AppButton(
            key: const Key('add-by-hand'),
            label: context.t('assistant.limit.by_hand'),
            onPressed: () => addTransaction(context),
          ),
        ],
      ],
    ),
  );
}

/// When there are messages again.
String limitText(AppStrings strings, String? resetsOn) => resetsOn == null
    ? strings.t('assistant.limit.text')
    : strings.t('assistant.limit.resets', {'date': formatIsoDay(strings, resetsOn)});

/// The photo of a message from before. The API gives it to its member alone.
class _SentPhoto extends StatefulWidget {
  const _SentPhoto({required this.load, required this.size});

  /// Loads it once, and again after a failure.
  final Future<Uint8List> Function() load;
  final double size;

  @override
  State<_SentPhoto> createState() => _SentPhotoState();
}

class _SentPhotoState extends State<_SentPhoto> {
  late Future<Uint8List> _bytes = widget.load();

  @override
  Widget build(BuildContext context) => FutureBuilder(
    future: _bytes,
    builder: (context, loaded) => switch (loaded) {
      AsyncSnapshot(data: final bytes?) => PhotoView(bytes, size: widget.size),
      AsyncSnapshot(hasError: true) => TextButton.icon(
        key: const Key('photo-again'),
        onPressed: () => setState(() {
          _bytes = widget.load();
        }),
        icon: const Icon(LucideIcons.refreshCw, size: 18),
        label: Text(context.t('assistant.photo.failed')),
      ),
      _ => SkeletonBlock(width: widget.size, height: widget.size, radius: AppRadius.nav),
    },
  );
}
