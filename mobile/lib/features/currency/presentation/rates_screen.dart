import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/currency.dart';
import '../domain/rate.dart';
import 'currency_picker.dart';
import 'currency_providers.dart';
import 'day_picker.dart';
import 'parts.dart';
import 'rate_screen.dart';

/// "Exchange rates" on "More": what every currency costs on a day, today at first, each as a sentence with where it
/// comes from. A tap on one shows it both ways round, and lets whoever may manage rates set their own.
class RatesScreen extends ConsumerStatefulWidget {
  const RatesScreen({super.key});

  @override
  ConsumerState<RatesScreen> createState() => _RatesScreenState();
}

class _RatesScreenState extends ConsumerState<RatesScreen> {
  /// Null for today, whichever day that is in the workspace.
  String? _day;
  final _search = TextEditingController();
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    // Midnight may have passed while the app was in the background, and only the API knows the workspace's day.
    _lifecycle = AppLifecycleListener(onShow: () => ref.invalidate(ratesLoaderProvider(null)));
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    _search.dispose();
    super.dispose();
  }

  /// Today in the workspace. Only the API knows it; without its answer the phone's own date is close enough.
  String _today() {
    final today = ref.read(ratesProvider(null)).value;
    return today == null || today.fromCache || today.on.isEmpty ? isoDay(ref.read(clockProvider)()) : today.on;
  }

  Future<void> _pickDay(String shown) async {
    final today = _today();
    final day = await pickDay(context, current: shown, first: firstRateDay, last: today, today: today);
    if (day != null && mounted) setState(() => _day = day == today ? null : day);
  }

  void _open(String code) => Navigator.of(context).push(
    MaterialPageRoute<void>(
      builder: (_) => RateScreen(foreign: code, day: _day),
    ),
  );

  Future<void> _add(String base) async {
    final currency = await pickCurrency(context, exclude: {base});
    if (currency != null && mounted) _open(currency.code);
  }

  void _load() => ref.invalidate(ratesLoaderProvider(_day));

  @override
  Widget build(BuildContext context) {
    // Watched beside the day that is shown: it says which day today is.
    ref.watch(ratesProvider(null));
    final loaded = ref.watch(ratesProvider(_day));
    final canManage = ref.watch(canProvider('multi_currency.manage'));
    final title = context.t('rates.title');
    // The permission can be in the capabilities although the module is off or the role has changed.
    if (loaded.error is ForbiddenFailure) {
      return AppPage(
        title: title,
        children: [RatesError(loaded.error!, onRetry: () => ref.invalidate(ratesLoaderProvider))],
      );
    }

    final rates = loaded.value;
    final on = _day ?? rates?.on;
    return AppPage(
      title: title,
      onRefresh: () async => _load(),
      bottom: rates == null || !canManage
          ? null
          : AppButton(
              key: const Key('rates-add'),
              label: context.t('rates.set'),
              icon: LucideIcons.plus,
              onPressed: () => _add(rates.baseCurrency),
            ),
      children: [
        AppListCard(
          children: [
            AppListRow(
              key: const Key('rates-day'),
              title: on == null || on.isEmpty
                  ? context.t('common.loading')
                  : _day == null && !(rates?.fromCache ?? false)
                  ? context.t('rates.today', {'date': formatIsoDay(context.strings, on)})
                  : formatIsoDay(context.strings, on),
              caption: context.t('rates.day_help'),
              trailing: const Icon(LucideIcons.calendar, color: AppColors.primary),
              onTap: () => _pickDay(on ?? ''),
            ),
          ],
        ),
        if (_day != null)
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: AppButton(
              key: const Key('rates-today'),
              label: context.t('rates.show_today'),
              kind: AppButtonKind.text,
              expand: false,
              onPressed: () => setState(() => _day = null),
            ),
          ),
        const SizedBox(height: AppSpacing.lg),
        AppTextField(
          key: const Key('rates-search'),
          controller: _search,
          label: context.t('rates.search'),
          textInputAction: TextInputAction.search,
          onChanged: (_) => setState(() {}),
        ),
        const SectionGap(),
        if (rates != null)
          ..._rates(context, rates, canManage: canManage)
        else if (loaded.hasError)
          RatesError(loaded.error!, onRetry: _load)
        else
          const LoadingBlocks(rows: 6, rowHeight: 100),
      ],
    );
  }

  List<Widget> _rates(BuildContext context, DayRates rates, {required bool canManage}) {
    final currencies = ref.watch(currenciesProvider).value ?? const CurrencyList([]);
    final found = mainFirst(
      rates.rates.where((rate) => currencyMatches(_search.text, rate.base, currencies.find(rate.base))),
      (rate) => rate.base,
    );
    final searching = _search.text.trim().isNotEmpty;
    final main = searching ? 0 : found.where((rate) => mainCurrencies.contains(rate.base)).length;

    Widget row(int index, {required int from, required int to}) {
      final rate = found[index];
      return CardRow(
        key: ValueKey('rate-${rate.base}'),
        first: index == from,
        last: index == to - 1,
        child: _RateRow(
          name: currencies.nameOf(context.strings, rate.base),
          rate: rate,
          day: rates.on,
          onTap: () => _open(rate.base),
        ),
      );
    }

    return [
      if (rates.fromCache) const OfflineNotice(),
      if (!canManage) ...[
        Text(context.t('rates.read_only'), style: AppText.caption),
        const SizedBox(height: AppSpacing.md),
      ],
      if (found.isEmpty) EmptyState(message: context.t(searching ? 'common.no_match' : 'rates.empty')),
      for (var i = 0; i < main; i++) row(i, from: 0, to: main),
      if (main > 0 && main < found.length) ...[
        const SectionGap(factor: 1.5),
        SectionTitle(title: context.t('rates.others')),
        const SizedBox(height: AppSpacing.sm),
      ],
      for (var i = main; i < found.length; i++) row(i, from: main, to: found.length),
    ];
  }
}

/// A currency by name, its rate as a sentence, and where the rate comes from.
class _RateRow extends ConsumerWidget {
  const _RateRow({required this.name, required this.rate, required this.day, required this.onTap});

  final String name;
  final CurrencyRate rate;
  final String day;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) => InkWell(
    onTap: onTap,
    child: Padding(
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(name, style: AppText.caption.copyWith(color: AppColors.ink)),
                Text(rateSentence(context, ref, rate.asSaid), style: AppText.rowAmount),
                RateOrigin(rate, day: day),
              ],
            ),
          ),
          const Icon(LucideIcons.chevronRightDir, size: 20, color: AppColors.muted),
        ],
      ),
    ),
  );
}
