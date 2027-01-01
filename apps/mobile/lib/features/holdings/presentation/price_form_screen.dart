import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider;
import '../../projects/projects_feature.dart' show FieldLabel;
import '../../transactions/transactions_feature.dart'
    show FilterChips, FilterChoice, Loading, baseCurrencyProvider, maxEntryAmount, partError;
import '../domain/holding.dart';
import 'holding_words.dart';
import 'holdings_providers.dart';
import 'parts.dart';
import 'saving.dart';

/// Opens the form for the workspace's own price of a gram of [metal]. It needs `holdings.manage`.
Future<void> typeMetalPrice(BuildContext context, {Metal metal = Metal.gold, int karat = 21}) =>
    openOwned<void>(context, _PriceForm(metal, metal == Metal.silver ? silverKarat : karat));

/// The price of a gram of gold or silver today: the world price, or one's own, which counts for the whole workspace. The days
/// before keep theirs.
class _PriceForm extends ConsumerStatefulWidget {
  const _PriceForm(this.metal, this.karat);

  final Metal metal;
  final int karat;

  @override
  ConsumerState<_PriceForm> createState() => _PriceFormState();
}

class _PriceFormState extends ConsumerState<_PriceForm> with WritingState {
  late var _which = (metal: widget.metal, karat: widget.karat);
  Money? _price;
  bool _unreadable = false;

  static const _fields = ['price_per_gram'];

  /// What is kept for a gram still has to be an amount once it is multiplied with grams.
  static const _largest = maxEntryAmount ~/ 1000;

  @override
  Map<String, String> get codes => holdingCodes;

  void _save() {
    final strings = context.strings;
    final wrong =
        moneyProblem(strings, _price, isUnreadable: _unreadable, missing: strings.t('worth.price.missing')) ??
        (_price!.amount > _largest ? strings.t('amount.too_large') : null);
    if (wrong != null) return refuse(localValidation({'price_per_gram': wrong}));
    // Without a day it is today, which the API knows better: it may be another day in the workspace.
    _send('save', {'price_per_gram': _price!.toJson()}, 'worth.price.saved');
  }

  void _send(String at, Map<String, Object?> price, String done) => send(
    () =>
        ref.read(holdingChangesProvider.notifier).price({'metal': _which.metal.name, 'karat': _which.karat, ...price}),
    at: at,
    done: (strings, _) => strings.t(done),
    then: (_) => closePage<void>(context),
  );

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final prices = ref.watch(metalPricesProvider);
    final known = priceOf(prices.value, _which.metal, _which.karat);
    final words = HoldingWords.of(context, ref);
    return LeaveGuard(
      unsaved: _price != null || _unreadable,
      saving: busy != null,
      child: AppPage(
        title: context.t('worth.price.title'),
        bottom: saveButton(
          key: const Key('price-save'),
          label: context.t('common.save'),
          fields: _fields,
          onPressed: _save,
        ),
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              unsureChange('worth.price.unsure'),
              Text(context.t('worth.price.text'), style: AppText.body.copyWith(color: AppColors.muted)),
              const SectionGap(),
              FieldLabel(context.t('worth.price.which')),
              FilterChips(
                label: context.t('worth.price.which'),
                children: [
                  for (final choice in [
                    for (final karat in goldKarats) (metal: Metal.gold, karat: karat),
                    (metal: Metal.silver, karat: silverKarat),
                  ])
                    FilterChoice(
                      key: ValueKey('price-of-${choice.metal.name}-${choice.karat}'),
                      label: choice.metal == Metal.silver
                          ? context.t('worth.price.silver')
                          : context.t('worth.price.gold', {'karat': choice.karat}),
                      selected: choice == _which,
                      onTap: () => change(const {'price_per_gram', 'karat'}, () => _which = choice),
                    ),
                ],
              ),
              const SizedBox(height: AppSpacing.md),
              Loading<List<MetalPrice>>(
                value: prices,
                rows: 1,
                onRetry: () => ref.invalidate(metalPricesLoaderProvider),
                builder: (context, _) => Semantics(
                  liveRegion: true,
                  child: Text(
                    switch (known) {
                      MetalPrice(perGram: final price?, day: final day?, :final isOwn) => context.t(
                        isOwn ? 'worth.price.own' : 'worth.price.feed',
                        {'price': words.money(price), 'date': words.day(day)},
                      ),
                      _ => context.t('worth.price.unknown'),
                    },
                    key: const Key('price-known'),
                    style: AppText.body,
                  ),
                ),
              ),
              if (known != null && known.isOwn && known.day != null) ...[
                Align(
                  alignment: AlignmentDirectional.centerStart,
                  child: AppButton(
                    key: const Key('price-take-away'),
                    label: context.t('worth.price.take_away'),
                    kind: AppButtonKind.text,
                    expand: false,
                    loading: busy == 'away',
                    onPressed: busy == null
                        ? () => _send('away', {'price_on': known.day, 'price_per_gram': null}, 'worth.price.taken_away')
                        : null,
                  ),
                ),
                problemAt('away'),
              ],
              const SectionGap(),
              AmountField(
                key: const Key('price-amount'),
                label: context.t('worth.price.own_label'),
                currency: ref.watch(baseCurrencyProvider),
                help: context.t(words.isAlone ? 'worth.price.own_hint' : 'worth.price.own_hint_all'),
                error: partError(error, 'price_per_gram'),
                onUnreadable: (unreadable) => _unreadable = unreadable,
                onChanged: (amount) => change(const {'price_per_gram'}, () => _price = amount),
              ),
            ],
          ),
        ],
      ),
    );
  }
}
