import 'package:flutter/services.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../app/app_strings.dart';
import '../theme/app_theme.dart';

/// A labelled input on `surface`. The label sits above the field so it stays readable in Arabic and English;
/// [error] (for example the API's message for this field) shows under it.
class AppTextField extends StatefulWidget {
  const AppTextField({
    super.key,
    required this.label,
    this.controller,
    this.hint,
    this.help,
    this.error,
    this.password = false,
    this.keyboardType,
    this.textInputAction,
    this.autofillHints,
    this.inputFormatters,
    this.onSubmitted,
    this.onChanged,
    this.enabled = true,
    this.autofocus = false,
    this.maxLength,
    this.leftToRight = false,
    this.isNumber = false,
  });

  final String label;
  final TextEditingController? controller;
  final String? hint;
  final String? help;
  final String? error;

  /// Hides the text and offers a "show" button.
  final bool password;
  final TextInputType? keyboardType;
  final TextInputAction? textInputAction;
  final Iterable<String>? autofillHints;
  final List<TextInputFormatter>? inputFormatters;
  final ValueChanged<String>? onSubmitted;
  final ValueChanged<String>? onChanged;
  final bool enabled;
  final bool autofocus;
  final int? maxLength;

  /// For values that are always written left to right: email addresses, codes, tokens.
  final bool leftToRight;

  /// A number with decimals: written left to right too, but it stands where the other texts of the page start.
  final bool isNumber;

  @override
  State<AppTextField> createState() => _AppTextFieldState();
}

class _AppTextFieldState extends State<AppTextField> {
  bool _obscured = true;

  @override
  Widget build(BuildContext context) {
    final leftToRight = widget.leftToRight || widget.isNumber;
    final isTurned = widget.isNumber && Directionality.of(context) == TextDirection.rtl;
    // The label belongs to the field, and what else stands on the page does not.
    return Semantics(
      container: true,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Padding(
            padding: const EdgeInsetsDirectional.only(start: AppSpacing.xs, bottom: 6),
            child: Text(
              widget.label,
              style: AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w600),
            ),
          ),
          TextField(
            controller: widget.controller,
            obscureText: widget.password && _obscured,
            keyboardType: widget.keyboardType,
            textInputAction: widget.textInputAction,
            autofillHints: widget.enabled ? widget.autofillHints : null,
            inputFormatters: [
              ...?widget.inputFormatters,
              if (widget.maxLength != null) LengthLimitingTextInputFormatter(widget.maxLength),
            ],
            onSubmitted: widget.onSubmitted,
            onChanged: widget.onChanged,
            enabled: widget.enabled,
            autofocus: widget.autofocus,
            autocorrect: !widget.password && !leftToRight,
            enableSuggestions: !widget.password && !leftToRight,
            textDirection: leftToRight || widget.password ? TextDirection.ltr : null,
            textAlign: isTurned ? TextAlign.end : TextAlign.start,
            style: AppText.body,
            decoration: InputDecoration(
              hintText: widget.hint,
              helperText: widget.help,
              helperMaxLines: 3,
              helperStyle: AppText.caption,
              errorText: widget.error,
              suffixIcon: widget.password
                  ? IconButton(
                      tooltip: context.t(_obscured ? 'common.show' : 'common.hide'),
                      icon: Icon(_obscured ? LucideIcons.eye : LucideIcons.eyeOff, color: AppColors.muted),
                      onPressed: () => setState(() => _obscured = !_obscured),
                    )
                  : null,
            ),
          ),
        ],
      ),
    );
  }
}
