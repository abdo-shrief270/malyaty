import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart';
import '../domain/transaction.dart';
import 'parts.dart';

/// "1 USD", with the number left to right and never on two lines.
String _oneOf(WidgetRef ref, String currency) =>
    '\u20661\u2069\u00A0${ref.watch(moneyFormatterProvider).currencyLabel(currency)}';

/// The rate of an amount in [foreign]: the one of the day, until somebody types another, either way round.
class RatePart extends ConsumerStatefulWidget {
  const RatePart({
    super.key,
    required this.foreign,
    required this.base,
    required this.day,
    required this.typed,
    required this.onChanged,
    this.error,
  });

  final String foreign;

  /// The base currency of the workspace.
  final String base;

  /// `YYYY-MM-DD`, or null for today.
  final String? day;

  /// What somebody typed so far, or null for the rate of the day.
  final TypedRate? typed;

  /// Called with the rate that is typed, or null for the one of the day. [problem] says why what is typed is no rate.
  final void Function(TypedRate? rate, String? problem) onChanged;

  /// The form's or the API's message.
  final String? error;

  @override
  ConsumerState<RatePart> createState() => _RatePartState();
}

class _RatePartState extends ConsumerState<RatePart> {
  late final _number = TextEditingController(text: widget.typed?.rate);
  late bool _isTyping = widget.typed != null;

  /// Whether the number says what one unit of the foreign currency costs. Until the user turns it round, it is the way
  /// the rate is said.
  late bool? _foreignFirst = widget.typed == null ? null : widget.typed!.per == widget.foreign;

  /// The number as it was typed, when there was a comma in it.
  String? _comma;

  @override
  void dispose() {
    _number.dispose();
    super.dispose();
  }

  String? _problem(BuildContext context, Decimal? number) {
    if (number == null) return context.t(_number.text.trim().isEmpty ? 'validation.required' : 'amount.number');
    if (number.isZero) return context.t('rates.error_zero');
    if (number.scale > CurrencyRate.decimals) return context.t('rates.error_decimals');
    if (number.compareTo(CurrencyRate.largest) > 0) return context.t('rates.error_large');
    return null;
  }

  void _changed({required bool foreignFirst}) {
    final number = typedDecimal(_number.text);
    final problem = _problem(context, number);
    setState(() => _comma = _number.text.contains(',') && problem == null ? '$number' : null);
    widget.onChanged(
      problem == null ? (rate: '$number', per: foreignFirst ? widget.foreign : widget.base) : null,
      problem,
    );
  }

  void _type(bool on, {required bool foreignFirst}) {
    setState(() => _isTyping = on);
    if (on) return _changed(foreignFirst: foreignFirst);
    _number.clear();
    _comma = null;
    widget.onChanged(null, null);
  }

  @override
  Widget build(BuildContext context) {
    final known = ref.watch(exchangeRateProvider((from: widget.foreign, to: widget.base, on: widget.day)));
    final rate = known.value;
    // Nobody knows one, or the API says so: the person has to.
    final isMissing = known.hasValue && rate == null;
    final foreignFirst = _foreignFirst ?? (rate == null || rate.asSaid.base == widget.foreign);
    final (one, other) = foreignFirst ? (widget.foreign, widget.base) : (widget.base, widget.foreign);
    return AppCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(context.t('transactions.rate'), style: AppText.caption),
          if (!_isTyping) ...[
            if (rate != null) ...[
              Text(rateSentence(context, ref, rate.asSaid), key: const Key('entry-rate-now'), style: AppText.rowTitle),
              RateOrigin(rate, day: widget.day ?? todayOnPhone(ref)),
            ] else
              Text(
                context.t(
                  isMissing
                      ? 'transactions.rate_none'
                      : known.hasError
                      ? 'transactions.rate_day'
                      : 'common.loading',
                ),
                style: AppText.body,
              ),
            FieldProblem(widget.error),
            AppButton(
              key: const Key('entry-rate-type'),
              label: context.t('transactions.rate_type'),
              kind: AppButtonKind.text,
              expand: false,
              onPressed: () => _type(true, foreignFirst: foreignFirst),
            ),
          ] else ...[
            const SizedBox(height: AppSpacing.sm),
            NumberFieldFocus(
              controller: _number,
              child: AppTextField(
                key: const Key('entry-rate'),
                controller: _number,
                label: context.t('rates.question', {
                  'one': _oneOf(ref, one),
                  'currency': ref.watch(moneyFormatterProvider).currencyLabel(other),
                }),
                error: widget.error,
                autofocus: widget.typed == null,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                textInputAction: TextInputAction.done,
                inputFormatters: const [NumberInputFormatter()],
                leftToRight: true,
                onChanged: (_) => _changed(foreignFirst: foreignFirst),
              ),
            ),
            if (_comma case final comma?) CommaReading(reading: '\u2066$comma\u2069'),
            const SizedBox(height: AppSpacing.sm),
            AppButton(
              key: const Key('entry-rate-turn'),
              label: context.t('rates.turn', {'one': _oneOf(ref, other)}),
              kind: AppButtonKind.text,
              expand: false,
              icon: LucideIcons.arrowUpDown,
              onPressed: () {
                setState(() => _foreignFirst = !foreignFirst);
                _changed(foreignFirst: !foreignFirst);
              },
            ),
            if (!isMissing)
              AppButton(
                key: const Key('entry-rate-day'),
                label: context.t('transactions.rate_day_again'),
                kind: AppButtonKind.text,
                expand: false,
                onPressed: () => _type(false, foreignFirst: foreignFirst),
              ),
          ],
        ],
      ),
    );
  }
}

/// What one unit of the first currency cost when [sent] became [received], as the rate is said: the number is one or
/// more. Null without two amounts.
CurrencyRate? unitPrice(Money? sent, Money? received, int Function(String currency) exponentOf) {
  if (sent == null || received == null || sent.amount <= 0 || received.amount <= 0) return null;
  // Amounts as whole numbers of the same small part.
  final (a, b) = (exponentOf(sent.currency), exponentOf(received.currency));
  final ten = BigInt.from(10);
  final left = BigInt.from(sent.amount) * ten.pow(b);
  final right = BigInt.from(received.amount) * ten.pow(a);
  final (base, quote, above, below) = right >= left
      ? (sent.currency, received.currency, right, left)
      : (received.currency, sent.currency, left, right);
  final number = Decimal(above * ten.pow(CurrencyRate.decimals) ~/ below, CurrencyRate.decimals);
  return CurrencyRate(
    base: base,
    quote: quote,
    number: number,
    opposite: CurrencyRate.oppositeOf(number) ?? Decimal.one,
    rateOn: '',
    source: RateSource.override,
  );
}

/// "1 USD = 54.23 EGP", of the two amounts of a transfer.
class UnitPrice extends ConsumerWidget {
  const UnitPrice({super.key, required this.sent, required this.received});

  final Money? sent;
  final Money? received;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final price = unitPrice(sent, received, ref.watch(moneyFormatterProvider).exponentOf);
    if (price == null) return const SizedBox.shrink();
    return Text(
      rateSentence(context, ref, price),
      key: const Key('unit-price'),
      style: AppText.body.copyWith(color: AppColors.muted),
    );
  }
}
