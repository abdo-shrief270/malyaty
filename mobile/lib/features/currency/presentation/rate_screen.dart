import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/currency.dart';
import '../domain/decimal.dart';
import '../domain/rate.dart';
import '../domain/typed_number.dart';
import 'currency_providers.dart';
import 'number_input.dart';
import 'parts.dart';

/// One currency on one day: its rate both ways round and where it comes from. Whoever may manage rates sets the
/// workspace's own for that day here, typed the way they say it, and removes it again.
class RateScreen extends ConsumerStatefulWidget {
  const RateScreen({super.key, required this.foreign, required this.day});

  final String foreign;

  /// As for [ratesProvider]: null for today.
  final String? day;

  @override
  ConsumerState<RateScreen> createState() => _RateScreenState();
}

class _RateScreenState extends ConsumerState<RateScreen> {
  final _typed = TextEditingController();

  /// The number as it was typed, when there was a comma in it.
  TypedNumber? _comma;

  /// Whether the number says what one unit of the foreign currency costs. Until the user turns it round, it is the way
  /// the rate is said.
  bool? _foreignFirst;
  bool _busy = false;
  bool _removing = false;
  Object? _error;

  @override
  void dispose() {
    _typed.dispose();
    super.dispose();
  }

  /// Why what is typed is no rate the API takes, or null.
  String? _problem(BuildContext context, Decimal? number) {
    if (number == null) {
      return context.t(_typed.text.trim().isEmpty ? 'validation.required' : 'amount.number');
    }
    if (number.isZero) return context.t('rates.error_zero');
    if (number.scale > CurrencyRate.decimals) return context.t('rates.error_decimals');
    if (number.compareTo(CurrencyRate.largest) > 0) return context.t('rates.error_large');
    return null;
  }

  Future<void> _run(Future<void> Function() write, String done, {bool removing = false}) async {
    setState(() {
      _busy = true;
      _removing = removing;
      _error = null;
    });
    try {
      await write();
      if (!mounted) return;
      showAppMessage(context, done);
      Navigator.of(context).pop();
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _save(DayRates rates, {required bool foreignFirst}) async {
    final number = typedDecimal(_typed.text);
    final problem = _problem(context, number);
    if (problem != null) return setState(() => _error = localValidation({'rate': problem}));
    final (base, quote) = foreignFirst ? (widget.foreign, rates.baseCurrency) : (rates.baseCurrency, widget.foreign);
    await _run(
      () => ref
          .read(rateChangesProvider.notifier)
          .set(on: rates.on, foreign: widget.foreign, base: base, quote: quote, rate: '$number'),
      context.t('rates.saved', {'date': formatIsoDay(context.strings, rates.on)}),
    );
  }

  Future<void> _remove(DayRates rates) async {
    final date = formatIsoDay(context.strings, rates.on);
    final confirmed = await showAppConfirm(
      context,
      title: context.t('rates.remove_title'),
      message: context.t('rates.remove_confirm', {'date': date}),
      confirmLabel: context.t('rates.remove'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    await _run(
      () => ref
          .read(rateChangesProvider.notifier)
          .remove(on: rates.on, foreign: widget.foreign, base: rates.baseCurrency),
      context.t('rates.removed'),
      removing: true,
    );
  }

  @override
  Widget build(BuildContext context) {
    final loaded = ref.watch(ratesProvider(widget.day));
    final canManage = ref.watch(canProvider('multi_currency.manage'));
    final currencies = ref.watch(currenciesProvider).value ?? const CurrencyList([]);
    final title = currencies.nameOf(context.strings, widget.foreign);
    final rates = loaded.value;
    if (rates == null) {
      return AppPage(
        title: title,
        children: [
          if (loaded.hasError)
            RatesError(loaded.error!, onRetry: () => ref.invalidate(ratesLoaderProvider(widget.day)))
          else
            const LoadingBlocks(rows: 2),
        ],
      );
    }

    final rate = rates.find(widget.foreign);
    final foreignFirst = _foreignFirst ?? (rate == null || rate.asSaid.base == widget.foreign);
    return AppPage(
      title: title,
      bottom: !canManage
          ? null
          : AppButton(
              key: const Key('rate-save'),
              label: context.t('common.save'),
              loading: _busy && !_removing,
              onPressed: _busy ? null : () => _save(rates, foreignFirst: foreignFirst),
            ),
      children: [
        if (rates.fromCache) const OfflineNotice(),
        _now(context, rates, rate),
        if (canManage) ...[
          if (rate?.source == RateSource.override) ...[
            const SizedBox(height: AppSpacing.md),
            AppButton(
              key: const Key('rate-remove'),
              label: context.t('rates.remove'),
              kind: AppButtonKind.danger,
              icon: LucideIcons.trash2,
              loading: _busy && _removing,
              onPressed: _busy ? null : () => _remove(rates),
            ),
          ],
          const SectionGap(factor: 1.5),
          ..._form(context, rates, rate, foreignFirst: foreignFirst),
        ] else ...[
          const SectionGap(),
          Text(context.t('rates.read_only'), style: AppText.caption),
        ],
      ],
    );
  }

  Widget _now(BuildContext context, DayRates rates, CurrencyRate? rate) {
    final provider = rate?.provider;
    return AppCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(formatIsoDay(context.strings, rates.on), style: AppText.caption),
          if (rate == null)
            Text(context.t('rates.none'), style: AppText.body)
          else ...[
            Text(rateSentence(context, ref, rate.asSaid), key: const Key('rate-now'), style: AppText.statFigure),
            Text(rateSentence(context, ref, rate.asSaid.flipped), style: AppText.body),
            const SizedBox(height: AppSpacing.xs),
            RateOrigin(rate, day: rates.on),
            if (provider != null && provider.isNotEmpty)
              Text(
                context.t('rates.published_by', {'provider': provider[0].toUpperCase() + provider.substring(1)}),
                style: AppText.caption,
              ),
          ],
        ],
      ),
    );
  }

  List<Widget> _form(BuildContext context, DayRates rates, CurrencyRate? now, {required bool foreignFirst}) {
    final (base, quote) = foreignFirst ? (widget.foreign, rates.baseCurrency) : (rates.baseCurrency, widget.foreign);
    final typed = readNumber(_typed.text);
    final number = typed?.value;
    // Said while typing only when no further digit can make it right.
    final starting = number == null ? _typed.text.trim().isEmpty || isUnfinished(_typed.text) : number.isZero;
    final typing = starting ? null : _problem(context, number);
    final valid = number != null && _problem(context, number) == null;
    final opposite = valid ? CurrencyRate.oppositeOf(number) : null;
    final error = _error;

    return [
      SectionTitle(title: context.t(now?.source == RateSource.override ? 'rates.change_yours' : 'rates.set')),
      const SizedBox(height: AppSpacing.md),
      NumberFieldFocus(
        controller: _typed,
        child: AppTextField(
          key: const Key('rate-number'),
          controller: _typed,
          label: context.t('rates.question', {'one': priceText(ref, '1', base), 'currency': currencyLabel(ref, quote)}),
          error: typing ?? fieldError(error, 'rate'),
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          textInputAction: TextInputAction.done,
          inputFormatters: const [NumberInputFormatter()],
          leftToRight: true,
          onChanged: (text) => setState(() {
            final typed = readNumber(text);
            _comma = typed != null && typed.comma ? typed : null;
            _error = null;
          }),
        ),
      ),
      if (_comma case final comma? when valid)
        CommaReading(
          reading: priceText(ref, comma.grouped, quote),
          other: comma.asDecimal == null ? null : priceText(ref, comma.asDecimal!.plain, quote),
          onOther: () => setState(() {
            _typed.value = comma.asDecimal!.toEdit;
            _comma = null;
            _error = null;
          }),
        ),
      const SizedBox(height: AppSpacing.sm),
      AppButton(
        key: const Key('rate-turn'),
        label: context.t('rates.turn', {'one': priceText(ref, '1', quote)}),
        kind: AppButtonKind.secondary,
        icon: LucideIcons.arrowUpDown,
        onPressed: () => setState(() {
          _foreignFirst = !foreignFirst;
          _error = null;
        }),
      ),
      if (opposite != null) ...[
        const SizedBox(height: AppSpacing.md),
        AppCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(context.t('rates.preview'), style: AppText.caption),
              Text(
                typedSentence(context, ref, base, quote, typed!.grouped),
                key: const Key('rate-preview'),
                style: AppText.rowTitle,
              ),
              Text(
                typedSentence(context, ref, quote, base, formatRate(opposite)),
                key: const Key('rate-preview-opposite'),
                style: AppText.body,
              ),
              if (now != null && _isFar(number!, foreignFirst ? now.number : now.opposite))
                Padding(
                  padding: const EdgeInsetsDirectional.only(top: AppSpacing.xs),
                  child: StatusText(context.t('rates.far')),
                ),
            ],
          ),
        ),
      ],
      const SizedBox(height: AppSpacing.md),
      Text(context.t('rates.day_only', {'date': formatIsoDay(context.strings, rates.on)}), style: AppText.caption),
      if (error is ApiFailure && fieldError(error, 'rate') == null)
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
          child: Semantics(
            liveRegion: true,
            child: Text(
              _message(context, error),
              key: const Key('form-error'),
              style: AppText.body.copyWith(color: AppColors.danger),
            ),
          ),
        ),
    ];
  }

  String _message(BuildContext context, ApiFailure error) {
    // The day, or a currency: no field of its own here, and the API's sentence says more than "check what you entered".
    if (error is ValidationFailure && error.fields.isNotEmpty) return error.first(error.fields.keys.first)!;
    if (error is NotFoundFailure && _removing) return context.t('rates.removed_already');
    return failureMessage(context.strings, error);
  }

  /// More than three times off: most often the two currencies are the wrong way round.
  static bool _isFar(Decimal typed, Decimal now) {
    final three = BigInt.from(3);
    return typed.compareTo(Decimal(now.unscaled * three, now.scale)) > 0 ||
        now.compareTo(Decimal(typed.unscaled * three, typed.scale)) > 0;
  }
}
