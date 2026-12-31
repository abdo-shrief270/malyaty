import 'package:flutter/services.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import 'claude_parts.dart';

/// The round box to write to Claude in, with its send button. It grows with the text. While [pending] the text can be
/// written but not sent. The parent empties the [controller] once the text is on its way.
///
/// With [onPhoto] it has a button for a photo; the parent picks it and hands its preview in as [photo], which can then be
/// sent without words.
class ClaudeBox extends StatefulWidget {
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

  @override
  State<ClaudeBox> createState() => _ClaudeBoxState();
}

class _ClaudeBoxState extends State<ClaudeBox> {
  static const double _radius = 26;

  void _send() {
    final text = widget.controller.text.trim();
    if (widget.pending || !widget.enabled || (text.isEmpty && widget.photo == null)) return;
    widget.onSend(text);
  }

  @override
  Widget build(BuildContext context) {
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
    ];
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
              Row(children: [...more, const Spacer(), send]),
            ],
          ],
        ),
      ),
    );
  }
}

class _BoxButton extends StatelessWidget {
  const _BoxButton({super.key, required this.icon, required this.label, required this.onPressed});

  final IconData icon;
  final String label;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) => IconButton(
    onPressed: onPressed,
    tooltip: label,
    icon: Icon(icon, size: 20),
    style: IconButton.styleFrom(
      foregroundColor: AppColors.primaryStrong,
      fixedSize: const Size.square(AppSpacing.touch),
      shape: const CircleBorder(),
    ),
  );
}
