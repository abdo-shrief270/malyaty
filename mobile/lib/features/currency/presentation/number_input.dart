import 'package:flutter/services.dart';

import '../domain/typed_number.dart';

/// Keeps a field a number of zero or more while it is typed: Western digits whatever the keyboard writes, a comma every
/// three, and one point for the decimals, whichever separator the phone's keypad has. A pasted amount is read as a
/// whole (`pastedNumber`); what is not clearly a number changes nothing. Read the field with `typedDecimal`.
class NumberInputFormatter extends TextInputFormatter {
  const NumberInputFormatter();

  static const _longest = 30;

  @override
  TextEditingValue formatEditUpdate(TextEditingValue oldValue, TextEditingValue newValue) {
    final now = newValue.text;
    final was = oldValue.text;
    if (now == was || now.isEmpty) return newValue;

    // What changed: `inserted` took the place of `removed` between `before` and `after`.
    final caret = newValue.selection.isValid ? newValue.selection.end : now.length;
    var after = now.substring(caret);
    if (!was.endsWith(after)) after = '';
    final head = now.substring(0, now.length - after.length);
    final wasHead = was.substring(0, was.length - after.length);
    final selected = oldValue.selection.isValid && !oldValue.selection.isCollapsed;
    var same = 0;
    while (same < head.length && same < wasHead.length && head[same] == wasHead[same]) {
      same++;
    }
    if (selected && oldValue.selection.start < same) same = oldValue.selection.start;
    if (!selected && same < head.length && same < wasHead.length) {
      // The keyboard put another text in the place of this one.
      same = 0;
      after = '';
    }
    final before = head.substring(0, same).replaceAll(',', '');
    final inserted = now.substring(same, now.length - after.length);
    after = after.replaceAll(',', '');

    final String? typed;
    if (inserted.isEmpty) {
      typed = '';
    } else {
      typed = inserted.length == 1 ? typedCharacter(inserted) : pastedNumber(inserted);
    }
    if (typed == null) return oldValue;

    var plain = '$before$typed$after';
    var plainCaret = before.length + typed.length;
    if (plain.length > _longest || '.'.allMatches(plain).length > 1) return oldValue;
    final zeros = RegExp(r'^0+(?=\d)').firstMatch(plain)?.end ?? 0;
    plain = plain.substring(zeros);
    plainCaret = plainCaret > zeros ? plainCaret - zeros : 0;

    final text = groupThousands(plain);
    var offset = 0;
    for (var passed = 0; offset < text.length && passed < plainCaret; offset++) {
      if (text[offset] != ',') passed++;
    }
    return TextEditingValue(
      text: text,
      selection: TextSelection.collapsed(offset: offset),
    );
  }
}
