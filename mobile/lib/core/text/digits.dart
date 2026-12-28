import 'package:flutter/services.dart';

/// Arabic-Indic (٠-٩) and Persian (۰-۹) digits as Western ones. Everything else stays as it is.
String westernDigits(String text) => String.fromCharCodes(
  text.runes.map(
    (rune) => switch (rune) {
      >= 0x0660 && <= 0x0669 => rune - 0x0660 + 0x30,
      >= 0x06F0 && <= 0x06F9 => rune - 0x06F0 + 0x30,
      _ => rune,
    },
  ),
);

/// A code as the API reads it, however it was typed or pasted: "123 456" and "١٢٣٤٥٦" are both "123456".
String normaliseCode(String text) => westernDigits(text).replaceAll(RegExp(r'\s'), '');

/// For a field that takes a code of digits: digits of any of the three kinds are shown as Western ones, and spaces and
/// other characters are dropped before the field's `maxLength` counts.
class CodeDigitsFormatter extends TextInputFormatter {
  const CodeDigitsFormatter();

  @override
  TextEditingValue formatEditUpdate(TextEditingValue oldValue, TextEditingValue newValue) {
    String clean(String text) => westernDigits(text).replaceAll(RegExp('[^0-9]'), '');
    final text = clean(newValue.text);
    if (text == newValue.text) return newValue;
    final end = newValue.selection.isValid ? newValue.selection.end : newValue.text.length;
    return TextEditingValue(
      text: text,
      selection: TextSelection.collapsed(offset: clean(newValue.text.substring(0, end)).length),
    );
  }
}
