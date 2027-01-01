import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/speech.dart';
import 'claude_parts.dart';
import 'claude_providers.dart';
import 'in_front.dart';

/// The round box to write to Claude in, with its send button. It grows with the text. While [pending] the text can be
/// written but not sent. The parent empties the [controller] once the text is on its way.
///
/// With [onPhoto] it has a button for a photo; the parent picks it and hands its preview in as [photo], which can then be
/// sent without words. With [withVoice] it has a microphone, on a phone that can turn speech into words: they come into the
/// box, and the user sends them.
class ClaudeBox extends ConsumerStatefulWidget {
  const ClaudeBox({
    super.key,
    required this.controller,
    required this.placeholder,
    required this.onSend,
    this.label,
    this.focusNode,
    this.pending = false,
    this.enabled = true,
    this.maxLength = 2000,
    this.onPhoto,
    this.photo,
    this.withVoice = false,
  });

  final TextEditingController controller;
  final String placeholder;

  /// Gets the words without the spaces around them. They are empty only when there is a [photo].
  final ValueChanged<String> onSend;

  /// What a screen reader calls the field. Without it that is the [placeholder].
  final String? label;
  final FocusNode? focusNode;
  final bool pending;
  final bool enabled;
  final int maxLength;
  final VoidCallback? onPhoto;
  final Widget? photo;
  final bool withVoice;

  @override
  ConsumerState<ClaudeBox> createState() => _ClaudeBoxState();
}

class _ClaudeBoxState extends ConsumerState<ClaudeBox> with InFront {
  static const double _radius = 26;

  /// In the plain storage of this phone, once its user has read who may process the sound.
  static const _toldKey = 'claude.voice_told';

  /// The microphone is open, or opening.
  StreamSubscription<String>? _hearing;
  bool _isStopping = false;

  /// What the box said when listening began, and what listening made of it.
  String _before = '';
  String _heard = '';

  /// A key of the strings: why there are no words.
  String? _voiceProblem;

  @override
  void initState() {
    super.initState();
    widget.controller.addListener(_onTyped);
  }

  /// The microphone is never open behind another app, page or tab. The phone's question for the permission hides nothing.
  @override
  void onInFront(bool isInFront) {
    if (!isInFront) _drop();
  }

  @override
  void didUpdateWidget(ClaudeBox old) {
    super.didUpdateWidget(old);
    if (old.controller != widget.controller) {
      old.controller.removeListener(_onTyped);
      widget.controller.addListener(_onTyped);
    }
    if (!widget.enabled) _drop();
  }

  @override
  void dispose() {
    unawaited(_hearing?.cancel());
    _hearing = null;
    widget.controller.removeListener(_onTyped);
    super.dispose();
  }

  /// Somebody corrects the words, or they are on their way: what is still heard would write over that.
  void _onTyped() {
    if (_hearing != null && widget.controller.text != _heard) _drop();
    if (_voiceProblem != null) setState(() => _voiceProblem = null);
  }

  /// Closes the microphone and keeps the words that are there.
  void _drop() {
    final hearing = _hearing;
    if (hearing == null) return;
    _hearing = null;
    unawaited(hearing.cancel());
    // Also from `didUpdateWidget` and `onInFront`, where the box is about to be built.
    WidgetsBinding.instance
      ..addPostFrameCallback((_) => mounted ? setState(() {}) : null)
      ..ensureVisualUpdate();
  }

  Future<void> _listen(Speech speech) async {
    final store = ref.read(keyValueStoreProvider);
    if (store.read(_toldKey) == null) {
      final goesOn = await showAppConfirm(
        context,
        title: context.t('claude.voice.first_title'),
        message: context.t('claude.voice.first'),
        confirmLabel: context.t('claude.voice.first_go'),
      );
      if (!goesOn || !mounted) return;
      unawaited(store.write(_toldKey, '1'));
    }
    if (_hearing != null || !widget.enabled) return;
    // The keyboard would type into what is being said.
    FocusManager.instance.primaryFocus?.unfocus();
    final now = widget.controller.text.trimRight();
    _before = now.isEmpty ? '' : '$now ';
    _heard = widget.controller.text;
    final untouched = _heard;
    late final StreamSubscription<String> hearing;
    void finish(String? problem) {
      if (!mounted || _hearing != hearing) return;
      setState(() {
        _hearing = null;
        _voiceProblem = problem;
      });
    }

    hearing = speech
        .listen(context.strings.languageCode)
        .listen(
          (words) {
            if (_hearing != hearing) return;
            _heard = '$_before$words'.characters.take(widget.maxLength).toString();
            widget.controller.value = TextEditingValue(
              text: _heard,
              selection: TextSelection.collapsed(offset: _heard.length),
            );
          },
          onError: (Object error) =>
              finish('claude.voice.${(error is SpeechFailure ? error.problem : SpeechProblem.failed).name}'),
          onDone: () => finish(_heard == untouched ? 'claude.voice.nothing' : null),
          cancelOnError: true,
        );
    setState(() {
      _hearing = hearing;
      _isStopping = false;
      _voiceProblem = null;
    });
  }

  Future<void> _stop(Speech speech) async {
    setState(() => _isStopping = true);
    await speech.stop();
  }

  void _send() {
    final text = widget.controller.text.trim();
    if (widget.pending || !widget.enabled || (text.isEmpty && widget.photo == null)) return;
    widget.onSend(text);
  }

  @override
  Widget build(BuildContext context) {
    final speech = widget.withVoice ? ref.watch(speechProvider) : null;
    final isHearing = _hearing != null;
    final field = ValueListenableBuilder(
      valueListenable: widget.controller,
      builder: (context, value, _) => Semantics(
        label: widget.label ?? widget.placeholder,
        child: TextField(
          key: const Key('claude-text'),
          controller: widget.controller,
          focusNode: widget.focusNode,
          enabled: widget.enabled,
          minLines: 1,
          maxLines: 5,
          // The key of the keyboard sends, as in every chat; a line that is full goes on in the next one by itself.
          keyboardType: TextInputType.text,
          textCapitalization: TextCapitalization.sentences,
          textInputAction: TextInputAction.send,
          onEditingComplete: () {},
          onSubmitted: (_) => _send(),
          inputFormatters: [LengthLimitingTextInputFormatter(widget.maxLength)],
          textDirection: writtenDirection(value.text),
          style: AppText.body,
          decoration: InputDecoration(
            hintText: widget.placeholder,
            hintMaxLines: 2,
            filled: false,
            isDense: true,
            border: InputBorder.none,
            enabledBorder: InputBorder.none,
            focusedBorder: InputBorder.none,
            disabledBorder: InputBorder.none,
            contentPadding: const EdgeInsetsDirectional.symmetric(vertical: 10),
          ),
        ),
      ),
    );
    final send = IconButton(
      key: const Key('claude-send'),
      onPressed: widget.pending || !widget.enabled ? null : _send,
      tooltip: context.t('claude.send'),
      icon: const Icon(LucideIcons.arrowUp, size: 20),
      style: IconButton.styleFrom(
        backgroundColor: AppColors.primary,
        foregroundColor: AppColors.onPrimary,
        disabledBackgroundColor: AppColors.primary.withValues(alpha: 0.6),
        disabledForegroundColor: AppColors.onPrimary,
        fixedSize: const Size.square(AppSpacing.touch),
        shape: const CircleBorder(),
      ),
    );
    final more = [
      if (widget.onPhoto != null)
        _BoxButton(
          key: const Key('claude-photo'),
          icon: LucideIcons.camera,
          label: context.t('claude.photo'),
          onPressed: widget.enabled ? widget.onPhoto : null,
        ),
      if (speech != null)
        isHearing
            ? _BoxButton(
                key: const Key('claude-voice-stop'),
                icon: LucideIcons.square,
                label: context.t('claude.voice.stop'),
                color: AppColors.danger,
                onPressed: _isStopping ? null : () => _stop(speech),
              )
            : _BoxButton(
                key: const Key('claude-voice'),
                icon: LucideIcons.mic,
                label: context.t('claude.voice'),
                onPressed: widget.enabled ? () => _listen(speech) : null,
              ),
    ];
    final voiceNote = isHearing ? 'claude.voice.listening' : _voiceProblem;
    return Material(
      key: const Key('claude-box'),
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(_radius),
      child: Padding(
        padding: const EdgeInsetsDirectional.all(AppSpacing.xs),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (widget.photo case final photo?)
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.md, AppSpacing.md, AppSpacing.md, 0),
                child: Align(alignment: AlignmentDirectional.centerStart, child: photo),
              ),
            if (more.isEmpty)
              Row(
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  const SizedBox(width: AppSpacing.lg),
                  Expanded(child: field),
                  const SizedBox(width: AppSpacing.sm),
                  send,
                ],
              )
            // Under the words: beside them nothing would be left for the words on a small phone with large text.
            else ...[
              Padding(
                padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.lg),
                child: field,
              ),
              if (voiceNote != null)
                Padding(
                  padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.lg, 0, AppSpacing.lg, AppSpacing.xs),
                  child: Semantics(
                    liveRegion: true,
                    child: Text(
                      context.t(voiceNote),
                      key: const Key('claude-voice-note'),
                      style: AppText.caption.copyWith(color: isHearing ? AppColors.primaryStrong : AppColors.muted),
                    ),
                  ),
                ),
              Row(children: [...more, const Spacer(), send]),
            ],
          ],
        ),
      ),
    );
  }
}

class _BoxButton extends StatelessWidget {
  const _BoxButton({
    super.key,
    required this.icon,
    required this.label,
    required this.onPressed,
    this.color = AppColors.primaryStrong,
  });

  final IconData icon;
  final String label;
  final VoidCallback? onPressed;
  final Color color;

  @override
  Widget build(BuildContext context) => IconButton(
    onPressed: onPressed,
    tooltip: label,
    icon: Icon(icon, size: 20),
    style: IconButton.styleFrom(
      foregroundColor: color,
      fixedSize: const Size.square(AppSpacing.touch),
      shape: const CircleBorder(),
    ),
  );
}
