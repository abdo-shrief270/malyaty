import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show currencyFeature;
import '../../people_ledger/people_ledger_feature.dart' show QuietLine;
import '../../projects/projects_feature.dart' show HandedIn;
import '../../transactions/transactions_feature.dart' show Named, PrivateNote, RecordRow, RoundIcon, maxEntryAmount;
import '../domain/holding.dart';
import 'holding_words.dart';
import 'price_form_screen.dart';
import 'saving.dart';

/// The refusals of holdings.yaml in the words of the app.
const holdingCodes = {
  'holdings_limit_reached': 'worth.error.limit',
  'holding_follows_price': 'worth.error.follows_price',
  'scheduled_limit_reached': 'worth.error.scheduled_limit',
};

/// Opens the pages about zakat. They know this feature, so they hand it in from their `onStart`.
typedef OpenZakat = void Function(BuildContext context);

final openZakatProvider = NotifierProvider<HandedIn<OpenZakat>, OpenZakat?>(HandedIn.new);

/// [openZakatProvider] for whoever may see their zakat.
final maySeeZakatProvider = Provider<OpenZakat?>(
  (ref) => ref.watch(canProvider('zakat.view')) ? ref.watch(openZakatProvider) : null,
);

/// What is wrong with an amount, or null. [missing] is what to say when there is none: nothing where it is not needed.
String? moneyProblem(AppStrings strings, Money? amount, {bool isUnreadable = false, String? missing}) {
  if (isUnreadable) return strings.t('amount.number');
  return switch (amount?.amount) {
    null => missing,
    <= 0 => strings.t('transactions.error.amount'),
    > maxEntryAmount => strings.t('amount.too_large'),
    _ => null,
  };
}

/// A line of what is owned or owed: an icon, its name, a word about it, and the amount.
class WorthRow extends StatelessWidget {
  const WorthRow({
    super.key,
    this.icon,
    required this.name,
    this.about = const [],
    required this.amount,
    this.other,
    this.isPrivate = false,
    this.onTap,
  });

  final IconData? icon;
  final String name;

  /// Lines under the name.
  final List<String> about;

  /// Null while its worth is not known.
  final Money? amount;

  /// The same in the currency of the workspace, when that is another.
  final Money? other;
  final bool isPrivate;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) => RecordRow(
    leading: icon == null ? null : RoundIcon(icon!),
    title: name,
    lines: [
      for (final line in about) Text(line, style: AppText.caption),
      if (isPrivate) const PrivateNote(),
    ],
    amount: switch (amount) {
      null => Text(context.t('worth.no_worth'), style: AppText.caption),
      final amount => Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          MoneyText(amount),
          if (other case final other? when other.currency != amount.currency) AboutMoney(other),
        ],
      ),
    },
    onTap: onTap,
  );
}

/// `about EGP 48,000`: in the currency of the workspace, at the rate of today.
class AboutMoney extends ConsumerWidget {
  const AboutMoney(this.money, {super.key});

  final Money money;

  @override
  Widget build(BuildContext context, WidgetRef ref) =>
      Text('${context.t('worth.about_in')} ${ref.watch(moneyFormatterProvider).format(money)}', style: AppText.caption);
}

/// What a total leaves out, and what to do about it: a price of gold that is not known, a currency without a rate, and what
/// the role of the member does not show. Also for the page of zakat.
class WorthGaps extends ConsumerWidget {
  const WorthGaps({
    super.key,
    this.withoutPrice = const [],
    this.currencies = const [],
    this.leavesOut = const [],
    this.onRates,
  });

  final List<Named> withoutPrice;
  final List<String> currencies;
  final List<String> leavesOut;

  /// Called when somebody comes back from the rates.
  final VoidCallback? onRates;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final mayPrice = ref.watch(canProvider('holdings.manage'));
    final mayRate = ref.watch(canProvider('multi_currency.manage'));
    final words = HoldingWords.of(context, ref);
    final formatter = ref.watch(moneyFormatterProvider);
    String said(String text, String? ask) => ask == null ? text : '$text ${context.t(ask)}';
    final notices = [
      if (withoutPrice.isNotEmpty)
        NoticeCard(
          key: const Key('gap-price'),
          icon: LucideIcons.gem,
          message: said(
            context.t('worth.missing.price', {'names': words.names(withoutPrice)}),
            mayPrice ? null : 'worth.missing.price_ask',
          ),
          actionLabel: mayPrice ? context.t('worth.price.type_gold') : null,
          onAction: mayPrice ? () => typeMetalPrice(context) : null,
        ),
      if (currencies.isNotEmpty)
        NoticeCard(
          key: const Key('gap-currency'),
          icon: LucideIcons.coins,
          message: said(
            context.t('worth.missing.currency', {'currencies': words.join(currencies.map(formatter.currencyLabel))}),
            mayRate ? null : 'worth.missing.currency_ask',
          ),
          actionLabel: mayRate ? context.t('worth.missing.type_rate') : null,
          onAction: mayRate
              ? () async {
                  await openOwned<void>(context, currencyFeature.settingsSections.single.builder(context));
                  onRates?.call();
                }
              : null,
        ),
    ];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final notice in notices) ...[const SizedBox(height: AppSpacing.md), notice],
        for (final part in leavesOut)
          if (const {'accounts', 'dues', 'scheduled'}.contains(part))
            QuietLine(key: ValueKey('left-out-$part'), icon: LucideIcons.info, text: context.t('worth.missing.$part')),
      ],
    );
  }
}

/// What holds for one type: the title of a list of them.
String typesTitle(AppStrings strings, HoldingType type) => strings.t('worth.types_many.${type.name}');
