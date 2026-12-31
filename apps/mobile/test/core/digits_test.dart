import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/text/digits.dart';

void main() {
  test('a code is the same code however it was written', () {
    for (final written in ['123456', '123 456', ' 123\u00A0456 ', '١٢٣٤٥٦', '١٢٣ ٤٥٦', '۱۲۳۴۵۶']) {
      expect(normaliseCode(written), '123456', reason: written);
    }
    expect(normaliseCode('٠٧٨٩'), '0789');
    expect(normaliseCode('۰۷۸۹'), '0789');
    expect(normaliseCode('abcd-ef12 '), 'abcd-ef12', reason: 'a recovery code keeps its letters and dashes');
  });

  test('the field shows Western digits and drops the rest, with the cursor in place', () {
    TextEditingValue typed(String text, int cursor) => const CodeDigitsFormatter().formatEditUpdate(
      TextEditingValue.empty,
      TextEditingValue(
        text: text,
        selection: TextSelection.collapsed(offset: cursor),
      ),
    );
    expect(typed('١٢٣ ٤٥٦', 7).text, '123456');
    expect(typed('١٢٣ ٤٥٦', 7).selection.end, 6);
    expect(typed('12 3', 3).selection.end, 2);
    expect(typed('12', 1).selection.end, 1);
  });
}
