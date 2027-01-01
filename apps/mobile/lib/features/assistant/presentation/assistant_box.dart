import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../ai/ai_feature.dart' show ClaudeBox;
import '../domain/chat_photo.dart';
import 'assistant_providers.dart';
import 'chat.dart' show Outgoing;

/// What is being written: words and a photo. The parent keeps it, and can put back what was not sent.
class Draft {
  final text = TextEditingController();
  final photo = ValueNotifier<ChatPhoto?>(null);

  bool get isEmpty => text.text.trim().isEmpty && photo.value == null;

  void put(Outgoing what) {
    text.text = what.text;
    photo.value = what.photo;
  }

  void clear() {
    text.clear();
    photo.value = null;
  }

  void dispose() {
    text.dispose();
    photo.dispose();
  }
}

/// The box to write to Claude in, with a photo and with the voice. It is empty once something was sent.
class AssistantBox extends ConsumerStatefulWidget {
  const AssistantBox({
    super.key,
    required this.draft,
    required this.placeholder,
    required this.onSend,
    this.label,
    this.focusNode,
    this.pending = false,
  });

  final Draft draft;
  final String placeholder;
  final ValueChanged<Outgoing> onSend;
  final String? label;
  final FocusNode? focusNode;

  /// Can be written in, not sent.
  final bool pending;

  @override
  ConsumerState<AssistantBox> createState() => _AssistantBoxState();
}

class _AssistantBoxState extends ConsumerState<AssistantBox> {
  bool _isPicking = false;
  PhotoProblem? _problem;

  Future<void> _addPhoto(ChatPhotos photos) async {
    if (_isPicking) return;
    final origin = await showAppSheet<PhotoOrigin>(
      context,
      title: context.t('claude.photo'),
      builder: (sheet) => Row(
        children: [
          for (final (origin, icon) in const [
            (PhotoOrigin.camera, LucideIcons.camera),
            (PhotoOrigin.gallery, LucideIcons.image),
          ])
            Expanded(
              child: ActionTile(
                key: ValueKey('photo-${origin.name}'),
                icon: icon,
                label: sheet.t('assistant.photo.${origin.name}'),
                primary: origin == PhotoOrigin.camera,
                onPressed: () => Navigator.of(sheet).pop(origin),
              ),
            ),
        ],
      ),
    );
    if (origin == null || !mounted) return;
    setState(() {
      _isPicking = true;
      _problem = null;
    });
    ChatPhoto? photo;
    PhotoProblem? problem;
    try {
      photo = await photos.pick(origin);
    } on PhotoFailure catch (failure) {
      problem = failure.problem;
    }
    if (!mounted) return;
    if (photo != null) widget.draft.photo.value = photo;
    setState(() {
      _isPicking = false;
      _problem = problem;
    });
  }

  void _send(String text) {
    final what = (text: text, photo: widget.draft.photo.value);
    widget.draft.clear();
    setState(() => _problem = null);
    widget.onSend(what);
  }

  @override
  Widget build(BuildContext context) {
    final photos = ref.watch(chatPhotosProvider);
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        ValueListenableBuilder(
          valueListenable: widget.draft.photo,
          builder: (context, photo, _) => ClaudeBox(
            controller: widget.draft.text,
            focusNode: widget.focusNode,
            placeholder: widget.placeholder,
            label: widget.label,
            pending: widget.pending || _isPicking,
            withVoice: true,
            onPhoto: photos == null ? null : () => _addPhoto(photos),
            photo: photo == null ? null : _Preview(photo, onRemove: () => widget.draft.photo.value = null),
            onSend: _send,
          ),
        ),
        if (_problem case final problem?)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.sm, end: AppSpacing.sm),
            child: Semantics(
              liveRegion: true,
              child: Text(
                context.t('assistant.photo.${problem.name}'),
                key: const Key('photo-problem'),
                style: AppText.caption.copyWith(color: AppColors.danger),
              ),
            ),
          ),
      ],
    );
  }
}

/// The photo that goes with the next message.
class _Preview extends StatelessWidget {
  const _Preview(this.photo, {required this.onRemove});

  final ChatPhoto photo;
  final VoidCallback onRemove;

  @override
  Widget build(BuildContext context) => Row(
    key: const Key('photo-preview'),
    mainAxisSize: MainAxisSize.min,
    spacing: AppSpacing.sm,
    children: [
      PhotoView(photo.bytes, size: 64),
      IconButton(
        key: const Key('photo-remove'),
        onPressed: onRemove,
        tooltip: context.t('assistant.photo.remove'),
        icon: const Icon(LucideIcons.x, size: 20),
      ),
    ],
  );
}

/// A photo cut to a square of [size].
class PhotoView extends StatelessWidget {
  const PhotoView(this.bytes, {super.key, required this.size});

  final Uint8List bytes;
  final double size;

  @override
  Widget build(BuildContext context) => ClipRRect(
    borderRadius: BorderRadius.circular(AppRadius.nav),
    child: Image.memory(
      bytes,
      width: size,
      height: size,
      // A photo of the camera needs 12 MB in memory at its full size.
      cacheWidth: (size * MediaQuery.devicePixelRatioOf(context)).ceil() * 2,
      fit: BoxFit.cover,
      gaplessPlayback: true,
      semanticLabel: context.t('assistant.photo.yours'),
      errorBuilder: (_, _, _) => SizedBox.square(
        dimension: size,
        child: const ColoredBox(
          color: AppColors.surface,
          child: Icon(LucideIcons.image, color: AppColors.muted),
        ),
      ),
    ),
  );
}
