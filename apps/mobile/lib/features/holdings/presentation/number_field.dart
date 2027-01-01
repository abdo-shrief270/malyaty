import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show CommaReading, NumberFieldFocus, NumberInputFormatter, typedDecimal;

/// A field for a number that is no money: a weight, a rate, liters. Where a comma can be read in two ways it says how it was
/// read.
class NumberField extends StatefulWidget {
  const NumberField({
    super.key,
    required this.controller,
    required this.label,
    required this.onChanged,
    this.help,
    this.error,
    this.autofocus = false,
    this.whole = false,
  });

  final TextEditingController controller;
  final String label;
  final VoidCallback onChanged;
  final String? help;
  final String? error;
  final bool autofocus;

  /// The keyboard has no decimal sign.
  final bool whole;

  @override
  State<NumberField> createState() => _NumberFieldState();
}

class _NumberFieldState extends State<NumberField> {
  /// What is typed has a comma in it.
  bool _comma = false;

  @override
  Widget build(BuildContext context) {
    final number = typedDecimal(widget.controller.text);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        NumberFieldFocus(
          controller: widget.controller,
          child: AppTextField(
            controller: widget.controller,
            label: widget.label,
            help: widget.help,
            error: widget.error,
            autofocus: widget.autofocus,
            keyboardType: TextInputType.numberWithOptions(decimal: !widget.whole),
            textInputAction: TextInputAction.next,
            inputFormatters: const [NumberInputFormatter()],
            leftToRight: true,
            onChanged: (text) {
              setState(() => _comma = text.contains(RegExp('[,،٬٫]')));
              widget.onChanged();
            },
          ),
        ),
        if (_comma && number != null) CommaReading(reading: '\u2066$number\u2069'),
      ],
    );
  }
}
