import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/typed_number.dart';

/// Lets only what belongs to a number into a field: Western digits whatever the keyboard writes, and the signs that
/// separate decimals or thousands. It never takes out or adds one: `readNumber` reads what is on the screen, so the
/// person sees what the app sees. A pasted amount loses the currency beside it; what holds anything else, such as a
/// minus, changes nothing. Put the field inside a [NumberFieldFocus] and read it with `typedDecimal`.
class NumberInputFormatter extends TextInputFormatter {
  const NumberInputFormatter();

  static const _longest = 30;
  static final _allowed = RegExp(r"^[\d.,٬' ]*$");

  @override
  TextEditingValue formatEditUpdate(TextEditingValue oldValue, TextEditingValue newValue) {
    if (newValue.text == oldValue.text) return newValue;
    final caret = newValue.selection.isValid ? newValue.selection.end : newValue.text.length;
    var text = tidyNumber(newValue.text);
    var offset = tidyNumber(newValue.text.substring(0, caret)).length;
    if (!_allowed.hasMatch(text)) {
      if (caret - _sameStart(oldValue.text, newValue.text) <= 1) return oldValue;
      final number = _withoutCurrency(text);
      if (number == null) return oldValue;
      text = number;
      offset = number.length;
    }
    if (text.length > _longest) return oldValue;
    return TextEditingValue(
      text: text,
      selection: TextSelection.collapsed(offset: offset),
    );
  }

  static int _sameStart(String a, String b) {
    var same = 0;
    while (same < a.length && same < b.length && a[same] == b[same]) {
      same++;
    }
    return same;
  }

  /// `1,250.50` of `EGP 1,250.50`, or null when that is not clearly one number of zero or more.
  static String? _withoutCurrency(String text) {
    var start = text.indexOf(RegExp(r'\d'));
    if (start < 0) return null;
    final end = text.lastIndexOf(RegExp(r'\d')) + 1;
    // `.50`, but not the point of `ج.م.50`.
    if (start > 0 && '.,'.contains(text[start - 1])) {
      if (start == 1 || !RegExp(r'\p{L}', unicode: true).hasMatch(text[start - 2])) start--;
    }
    final number = text.substring(start, end);
    final around = text.substring(0, start) + text.substring(end);
    return _allowed.hasMatch(number) && !RegExp('[-−–]').hasMatch(around) ? number : null;
  }
}

extension TypedNumberInField on TypedNumber {
  /// The number for a field, with the caret after it.
  TextEditingValue get toEdit => TextEditingValue(
    text: plain,
    selection: TextSelection.collapsed(offset: plain.length),
  );
}

/// Shows the number in a field as it was understood, `1,250.50`, once the person leaves it. For editing the commas are
/// out again: taking a digit out of `1,250` would leave `1,20`, which is another number.
class NumberFieldFocus extends StatefulWidget {
  const NumberFieldFocus({super.key, required this.controller, required this.child, this.onChanged});

  final TextEditingController controller;

  /// The field with that [controller].
  final Widget child;

  /// Called with whether the person is in the field, after its text was written the other way. It is the same number.
  final ValueChanged<bool>? onChanged;

  @override
  State<NumberFieldFocus> createState() => _NumberFieldFocusState();
}

class _NumberFieldFocusState extends State<NumberFieldFocus> {
  void _moved(bool inside) {
    final now = widget.controller.value;
    final typed = readNumber(now.text);
    if (typed != null) {
      final text = inside ? typed.plain : typed.grouped;
      // The caret stays before the same digit.
      int moved(int offset) {
        if (offset < 0) return offset;
        final digit = RegExp(r'\d');
        var after = digit.allMatches(now.text, offset).length;
        var at = text.length;
        while (after > 0) {
          if (digit.hasMatch(text[--at])) after--;
        }
        return at;
      }

      if (text != now.text) {
        widget.controller.value = TextEditingValue(
          text: text,
          selection: TextSelection(
            baseOffset: moved(now.selection.baseOffset),
            extentOffset: moved(now.selection.extentOffset),
          ),
        );
      }
    }
    widget.onChanged?.call(inside);
  }

  @override
  Widget build(BuildContext context) => Focus(
    canRequestFocus: false,
    skipTraversal: true,
    includeSemantics: false,
    onFocusChange: _moved,
    child: widget.child,
  );
}

/// Under a field in which a comma was typed: how it was read ([reading]). Where a decimal comma would be possible too,
/// a button takes that: the keypad of some phones has only a comma, so `12.505` can be typed there in no other way.
class CommaReading extends StatelessWidget {
  const CommaReading({super.key, required this.reading, this.other, this.onOther});

  /// `12,505 KWD`
  final String reading;

  /// `12.505 KWD`, or null when there is no other way to read it.
  final String? other;
  final VoidCallback? onOther;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(top: 6, start: AppSpacing.xs),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Semantics(
          liveRegion: true,
          child: Text(
            context.t('amount.reads_as', {'number': reading}),
            key: const Key('number-reads-as'),
            style: AppText.caption,
          ),
        ),
        if (other case final other?)
          AppButton(
            key: const Key('number-read-other'),
            label: context.t('amount.read_other', {'number': other}),
            kind: AppButtonKind.text,
            expand: false,
            onPressed: onOther,
          ),
      ],
    ),
  );
}
