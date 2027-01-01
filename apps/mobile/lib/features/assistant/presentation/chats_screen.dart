import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show OwnerGuard;
import '../data/assistant_api.dart';
import '../domain/conversation.dart';
import 'card_view.dart' show isolated;

/// Opens the chats of before. The answer is the id of the one to open; [onDeleted] hears of each that was deleted.
Future<String?> pickChat(BuildContext context, {required ValueChanged<String> onDeleted}) => Navigator.of(context).push(
  MaterialPageRoute<String>(
    builder: (_) => OwnerGuard(child: _Chats(onDeleted: onDeleted)),
  ),
);

class _Chats extends ConsumerStatefulWidget {
  const _Chats({required this.onDeleted});

  final ValueChanged<String> onDeleted;

  @override
  ConsumerState<_Chats> createState() => _ChatsState();
}

class _ChatsState extends ConsumerState<_Chats> {
  /// Null until the first page is there.
  List<Conversation>? _chats;
  String? _next;
  bool _isLoading = false;
  ApiFailure? _error;
  String? _deleting;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load({bool isFresh = false}) async {
    if (_isLoading) return;
    setState(() {
      _isLoading = true;
      _error = null;
    });
    try {
      final page = await ref.read(assistantApiProvider).chats(cursor: isFresh ? null : _next);
      if (!mounted) return;
      setState(() {
        final known = isFresh ? const <Conversation>[] : _chats ?? const [];
        _chats = [
          ...known,
          // One that was written in meanwhile moved up, and the pages with it.
          for (final chat in page.chats)
            if (!known.any((each) => each.id == chat.id)) chat,
        ];
        _next = page.nextCursor;
        _isLoading = false;
      });
    } on ApiFailure catch (failure) {
      if (!mounted) return;
      setState(() {
        _error = failure;
        _isLoading = false;
      });
    }
  }

  Future<void> _delete(Conversation chat) async {
    if (_deleting != null) return;
    final goesOn = await showAppConfirm(
      context,
      title: isolated(chat.title),
      message: context.t('assistant.chats.delete_text'),
      confirmLabel: context.t('assistant.chats.delete'),
      cancelLabel: context.t('assistant.chats.keep'),
      danger: true,
    );
    if (!goesOn || !mounted) return;
    setState(() => _deleting = chat.id);
    ApiFailure? problem;
    try {
      await ref.read(assistantApiProvider).delete(chat.id);
    } on NotFoundFailure {
      // Another device was faster.
    } on ApiFailure catch (failure) {
      problem = failure;
    }
    if (problem == null) widget.onDeleted(chat.id);
    if (!mounted) return;
    setState(() {
      _deleting = null;
      if (problem == null) _chats = [..._chats!.where((each) => each.id != chat.id)];
    });
    if (problem != null) showAppMessage(context, failureMessage(context.strings, problem));
  }

  @override
  Widget build(BuildContext context) {
    final chats = _chats;
    final error = _error;
    return AppPage(
      title: context.t('assistant.chats.title'),
      onRefresh: () => _load(isFresh: true),
      children: [
        if (chats == null && error != null)
          ErrorState.of(context, error, onRetry: _load)
        else if (chats == null)
          const LoadingBlocks()
        else ...[
          if (chats.isEmpty && _next == null)
            EmptyState(message: context.t('assistant.chats.empty'))
          else if (chats.isNotEmpty)
            AppListCard(
              children: [
                for (final chat in chats)
                  AppListRow(
                    key: ValueKey('chat-${chat.id}'),
                    title: isolated(chat.title),
                    caption: switch (chat.lastMessageAt) {
                      final at? => formatMoment(context.strings, at),
                      null => null,
                    },
                    trailing: IconButton(
                      key: ValueKey('delete-${chat.id}'),
                      onPressed: _deleting == null ? () => _delete(chat) : null,
                      tooltip: context.t('assistant.chats.delete_named', {'title': isolated(chat.title)}),
                      icon: const Icon(LucideIcons.trash2, size: 20),
                    ),
                    onTap: _deleting == chat.id ? null : () => closePage(context, chat.id),
                  ),
              ],
            ),
          if (error != null) FormError(error),
          if (_next != null)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
              child: AppButton(
                key: const Key('chats-more'),
                label: context.t(error == null ? 'common.show_more' : 'common.try_again'),
                kind: AppButtonKind.secondary,
                loading: _isLoading,
                onPressed: _load,
              ),
            ),
        ],
      ],
    );
  }
}
