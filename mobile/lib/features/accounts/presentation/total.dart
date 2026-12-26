import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/workspace/choice_screen.dart' show currencyName;
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/account.dart';
import 'accounts_providers.dart';
import 'accounts_screen.dart';

/// What the accounts in use come to: a label, one large number in the base currency and a plain sentence. More debts than
/// money is said in words and not as a bare minus. Currencies that are not in it are named, and so is it when accounts
/// that only this member sees are.
class AccountsTotal extends ConsumerWidget {
  const AccountsTotal(this.list, {super.key});

  final AccountList list;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final hidden = ref.watch(balanceHiddenProvider);
    final totals = list.totals;
    final muted = AppText.body.copyWith(color: AppColors.muted);
    if (totals == null) {
      return Text(context.t('accounts.total_unknown'), key: const Key('accounts-total-unknown'), style: muted);
    }
    // The currency stays on the line of its number.
    String money(Money amount) =>
        ref.watch(moneyFormatterProvider).format(amount, sign: MoneySign.none).replaceAll(' ', '\u00A0');
    final hasDebts = totals.debts.amount != 0;
    // While amounts are hidden, neither the label nor the sentence tells which way they go.
    final label = hidden
        ? 'accounts.total.hidden'
        : totals.net.isNegative
        ? 'accounts.total.owed'
        : 'accounts.total.all';
    final sentence = totals.net.isNegative
        ? context.t('accounts.total.sentence_owed', {'assets': money(totals.assets), 'debts': money(totals.debts)})
        : hasDebts
        ? context.t('accounts.total.sentence_debts', {'debts': money(totals.debts)})
        : context.t('accounts.total.sentence');

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (list.hasTotal) ...[
          Text(context.t(label), style: AppText.heroLabel),
          MoneyText(totals.net, key: const Key('accounts-total'), style: AppText.heroFigure, sign: MoneySign.none),
          if (!hidden) Text(sentence, style: muted),
          if (list.inUse.any((account) => account.isPrivate))
            Text(context.t('accounts.total.private'), key: const Key('accounts-total-private'), style: AppText.caption),
          if (totals.isConverted)
            Text(
              totals.ratesOn == null
                  ? context.t('accounts.total.converted')
                  : context.t('accounts.total.converted_on', {'date': formatIsoDay(context.strings, totals.ratesOn!)}),
              style: AppText.caption,
            ),
        ],
        if (totals.missingCurrencies.isNotEmpty)
          Padding(
            padding: EdgeInsetsDirectional.only(top: list.hasTotal ? AppSpacing.sm : 0),
            child: StatusText(
              context.t(list.hasTotal ? 'accounts.total.missing' : 'accounts.total.missing_all', {
                'currencies': totals.missingCurrencies
                    .map((code) => currencyName(context.strings, code))
                    .join(context.t('common.list_separator')),
              }),
            ),
          ),
      ],
    );
  }
}

/// The home widget `account_balances`: the same total as a tile. A tap opens the accounts.
class AccountBalancesTile extends ConsumerStatefulWidget {
  const AccountBalancesTile({super.key});

  @override
  ConsumerState<AccountBalancesTile> createState() => _AccountBalancesTileState();
}

class _AccountBalancesTileState extends ConsumerState<AccountBalancesTile> {
  @override
  void initState() {
    super.initState();
    final loader = ref.read(accountsLoaderProvider.notifier);
    scheduleMicrotask(loader.refresh);
  }

  @override
  Widget build(BuildContext context) {
    // Pulling the home screen down loads the capabilities again: the balances follow.
    ref.listen(capabilitiesProvider, (before, now) {
      if (before?.value != null && now.value != null && !identical(before!.value, now.value)) {
        ref.read(accountsLoaderProvider.notifier).refresh();
      }
    });
    final accounts = ref.watch(accountsProvider);
    final hidden = ref.watch(balanceHiddenProvider);
    final list = accounts.value;
    final totals = list?.totals;
    final missing = totals?.missingCurrencies ?? const [];

    Widget words(String key, [Map<String, Object?> params = const {}]) =>
        Text(context.t(key, params), style: AppText.caption);
    final Widget figure;
    if (list == null) {
      figure = accounts.hasError
          ? words('accounts.tile.failed')
          : Semantics(
              label: context.t('common.loading'),
              child: const Padding(
                padding: EdgeInsetsDirectional.symmetric(vertical: AppSpacing.xs),
                child: SkeletonBlock(height: 22, width: 90, radius: AppRadius.nav),
              ),
            );
    } else if (list.inUse.isEmpty) {
      figure = words('accounts.tile.empty');
    } else if (!list.hasTotal) {
      figure = words('accounts.tile.no_total');
    } else {
      figure = Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          // Not in the label, which has one line. While amounts are hidden nothing tells which way they go.
          if (!hidden && totals!.net.isNegative) words('accounts.total.owed'),
          MoneyText(totals!.net, style: AppText.statFigure, sign: MoneySign.none),
          if (missing.isNotEmpty)
            words('accounts.tile.missing', {'currencies': missing.join(context.t('common.list_separator'))}),
        ],
      );
    }

    return StatTile(
      key: const Key('account-balances'),
      label: context.t('accounts.tile.label'),
      onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const AccountsScreen())),
      child: figure,
    );
  }
}
