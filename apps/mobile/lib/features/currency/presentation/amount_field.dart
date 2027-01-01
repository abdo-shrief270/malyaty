import 'dart:math' as math;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/typed_number.dart';
import 'number_input.dart';

/// The field for an amount of money: large figures, the keypad with decimals where [currency] has any, digits of any
/// kind, and integer minor units out. It never rounds: too many decimals are said under the field. A comma is read as
/// on the web (`readNumber`), and the field says how.
///
/// The form keeps what [onChanged] gives and sends it. It is null while the field is empty or holds no valid amount, and
/// the field itself explains the second case; for the first the form passes [error] when it is submitted. Where nothing
/// typed is as good as 0, [emptyIsZero] tells the two apart: an empty field gives 0, and null is left for text that is no
/// amount. Nothing is given before something changes: until then the form has [initialAmount], or 0. Another
/// [currency] reads the same digits again and calls [onChanged] too. The amount is never negative: which way the money
/// goes is the form's to ask. To show another amount from outside, give the field another key.
class AmountField extends ConsumerStatefulWidget {
  const AmountField({
    super.key,
    required this.label,
    required this.currency,
    required this.onChanged,
    this.onUnreadable,
    this.initialAmount,
    this.initialText,
    this.emptyIsZero = false,
    this.onCurrencyTap,
    this.error,
    this.help,
    this.enabled = true,
    this.autofocus = false,
    this.textInputAction,
    this.onSubmitted,
  });

  final String label;

  /// ISO 4217.
  final String currency;
  final ValueChanged<Money?> onChanged;

  /// Told before every [onChanged] whether what is typed is no amount, for a form where an empty field is fine.
  final ValueChanged<bool>? onUnreadable;

  /// In minor units.
  final int? initialAmount;

  /// Instead of [initialAmount], for what is no amount of [currency]: the field says at once what is wrong with it.
  final String? initialText;

  /// An empty field counts as 0, which it shows as its hint.
  final bool emptyIsZero;

  /// Makes the currency a button, for a form that lets the user pick another one (`pickCurrency`).
  final VoidCallback? onCurrencyTap;

  /// The form's or the API's message for this field.
  final String? error;
  final String? help;
  final bool enabled;
  final bool autofocus;
  final TextInputAction? textInputAction;
  final ValueChanged<String>? onSubmitted;

  @override
  ConsumerState<AmountField> createState() => _AmountFieldState();
}

class _AmountFieldState extends ConsumerState<AmountField> {
  late final TextEditingController _text;

  /// Whether the person is in the field.
  bool _inside = false;

  /// The number as it was typed, when there was a comma in it.
  TypedNumber? _comma;

  int get _exponent => ref.read(moneyFormatterProvider).exponentOf(widget.currency);

  @override
  void initState() {
    super.initState();
    final initial = widget.initialAmount;
    _text = TextEditingController(
      text: widget.initialText ?? (initial == null ? '' : amountToType(initial, exponent: _exponent)),
    );
  }

  @override
  void didUpdateWidget(AmountField old) {
    super.didUpdateWidget(old);
    if (old.currency != widget.currency) _readAgain();
  }

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  /// The same digits mean another amount now. After this frame, because the form is being built.
  void _readAgain() => WidgetsBinding.instance.addPostFrameCallback((_) {
    if (mounted) _changed();
  });

  void _changed() {
    setState(() {});
    final (:amount, :problem) = typedAmount(_text.text, exponent: _exponent);
    widget.onUnreadable?.call(problem != null);
    if (amount == null && problem == null && widget.emptyIsZero) return widget.onChanged(Money(0, widget.currency));
    widget.onChanged(amount == null ? null : Money(amount, widget.currency));
  }

  void _typed(String text) {
    final typed = readNumber(text);
    _comma = typed != null && typed.comma ? typed : null;
    _changed();
  }

  String? _problem(BuildContext context, AmountProblem? problem, String currency, int exponent) => switch (problem) {
    null => null,
    // Whoever is typing knows; the form that was submitted has to be told.
    AmountProblem.notANumber when _inside && widget.error == null && isUnfinished(_text.text) => null,
    AmountProblem.notANumber => context.t('amount.number'),
    AmountProblem.tooLarge => context.t('amount.too_large'),
    AmountProblem.tooManyDecimals when exponent == 0 => context.t('amount.no_decimals', {'currency': currency}),
    AmountProblem.tooManyDecimals => context.t('amount.decimals', {'currency': currency, 'count': exponent}),
  };

  @override
  Widget build(BuildContext context) {
    ref.listen(moneyFormatterProvider.select((f) => f.exponentOf(widget.currency)), (_, _) => _readAgain());
    final formatter = ref.watch(moneyFormatterProvider);
    final exponent = formatter.exponentOf(widget.currency);
    final currency = formatter.currencyLabel(widget.currency);
    final rtl = Directionality.of(context) == TextDirection.rtl;
    final problem = typedAmount(_text.text, exponent: exponent).problem;
    final error = _problem(context, problem, currency, exponent) ?? widget.error;
    // As everywhere: the code before the number in English, the currency after it in Arabic. The side it is on follows
    // the reading direction.
    final unit = _Unit(label: currency, onTap: widget.enabled ? widget.onCurrencyTap : null);
    final before = formatter.languageCode != 'ar';
    const slot = BoxConstraints(minHeight: AppSpacing.touchPrimary);
    String written(TypedNumber number) =>
        before ? '$currency\u00A0\u2066${number.grouped}\u2069' : '\u2066${number.grouped}\u2069\u00A0$currency';
    final decimal = _comma?.asDecimal;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        Padding(
          padding: const EdgeInsetsDirectional.only(start: AppSpacing.xs, bottom: 6),
          child: ExcludeSemantics(
            child: Text(
              widget.label,
              style: AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w600),
            ),
          ),
        ),
        NumberFieldFocus(
          controller: _text,
          onChanged: (inside) => setState(() => _inside = inside),
          child: LayoutBuilder(
            builder: (context, constraints) => Semantics(
              label: '${widget.label}${context.t('common.list_separator')}$currency',
              child: TextField(
                controller: _text,
                enabled: widget.enabled,
                autofocus: widget.autofocus,
                keyboardType: TextInputType.numberWithOptions(decimal: exponent > 0),
                textInputAction: widget.textInputAction,
                inputFormatters: const [NumberInputFormatter()],
                autocorrect: false,
                enableSuggestions: false,
                onChanged: _typed,
                onSubmitted: widget.onSubmitted,
                textDirection: TextDirection.ltr,
                textAlign: rtl ? TextAlign.end : TextAlign.start,
                style: _figure(context, constraints.maxWidth, currency),
                strutStyle: StrutStyle(fontFamily: AppText.fontFamily, fontSize: _large.fontSize, height: 1.3),
                decoration: InputDecoration(
                  hintText: '0',
                  hintStyle: _large.copyWith(color: AppColors.muted),
                  hintTextDirection: TextDirection.ltr,
                  // Widgets, because the plain texts would follow the alignment of the number.
                  helper: widget.help == null
                      ? null
                      : Text(widget.help!, style: AppText.caption, textAlign: TextAlign.start),
                  error: error == null
                      ? null
                      : Text(
                          error,
                          style: AppText.caption.copyWith(color: AppColors.danger),
                          textAlign: TextAlign.start,
                        ),
                  prefixIcon: before ? unit : null,
                  suffixIcon: before ? null : unit,
                  prefixIconConstraints: slot,
                  suffixIconConstraints: slot,
                ),
              ),
            ),
          ),
        ),
        if (_comma case final comma? when problem == null)
          CommaReading(
            reading: written(comma),
            other: decimal == null || decimal.fraction.length > exponent ? null : written(decimal),
            onOther: () {
              _text.value = decimal!.toEdit;
              _comma = null;
              _changed();
            },
          ),
      ],
    );
  }

  static final _large = AppText.pageTitle.copyWith(
    fontSize: 32,
    height: 1.3,
    fontFeatures: AppText.statFigure.fontFeatures,
  );

  /// The large style, smaller for an amount that would not fit beside its currency.
  TextStyle _figure(BuildContext context, double width, String currency) {
    final scaler = MediaQuery.textScalerOf(context);
    double wide(String text, TextStyle style) {
      final painter = TextPainter(
        text: TextSpan(text: text, style: style),
        textDirection: TextDirection.ltr,
        textScaler: scaler,
        maxLines: 1,
      )..layout();
      final result = painter.width;
      painter.dispose();
      return result;
    }

    final room = width - wide(currency, _Unit.style) - _Unit.around(withButton: widget.onCurrencyTap != null) - 36;
    final needed = wide(_text.text, _large);
    if (needed <= room || room <= 0) return _large;
    return _large.copyWith(fontSize: math.max(14, _large.fontSize! * room / needed));
  }
}

/// The currency beside the number, on its own or as a button.
class _Unit extends StatelessWidget {
  const _Unit({required this.label, this.onTap});

  static final style = AppText.button.copyWith(color: AppColors.muted);

  /// What stands around the label: padding and the arrow.
  static double around({required bool withButton}) => AppSpacing.lg + AppSpacing.sm + (withButton ? 20 : 0);

  final String label;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final content = Padding(
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.md),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(label, style: onTap == null ? style : style.copyWith(color: AppColors.primary)),
          if (onTap != null) const Icon(LucideIcons.chevronDown, size: 20, color: AppColors.primary),
        ],
      ),
    );
    if (onTap == null) return ExcludeSemantics(child: Center(widthFactor: 1, child: content));
    return Tooltip(
      message: context.t('amount.change_currency'),
      child: InkWell(
        key: const Key('amount-currency'),
        borderRadius: BorderRadius.circular(AppRadius.field),
        onTap: onTap,
        child: Center(widthFactor: 1, child: content),
      ),
    );
  }
}
