import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountScreen, accountsLoaderProvider, addAccount;
import '../../projects/projects_feature.dart' show Loaded, workOwnerProvider;
import '../../scheduled/scheduled_feature.dart' show addCardInstalments, cardInstalmentsLoaderProvider;
import '../../transactions/transactions_feature.dart'
    show EyeAction, Loading, OfflineNotice, OwnerGuard, PrivateNote, moveMoneyInto, todayOnPhone;
import '../domain/card.dart';
import 'card_settings_screen.dart';
import 'card_suggestions.dart';
import 'cards_providers.dart';
import 'on_card.dart';
import 'parts.dart';

/// Opens the page of the credit card with the account [accountId]. It needs `credit_cards.view`.
Future<void> openCard(BuildContext context, String accountId) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OwnerGuard(child: CardPage(accountId))));

/// One card: what is to pay and by when, what the bank probably took, the limit, what is paid in instalments, the
/// statements, what was bought since the last one and what came back. Without what the bank agreed on there is no
/// statement and no day to pay, so that is asked for first.
class CardPage extends ConsumerStatefulWidget {
  const CardPage(this.id, {super.key});

  final String id;

  @override
  ConsumerState<CardPage> createState() => _CardPageState();
}

class _CardPageState extends ConsumerState<CardPage> {
  String get _id => widget.id;

  /// The accounts are looked at before the form opens.
  bool _opening = false;

  /// Everything that is on the screen. What nobody asked for yet is not asked for here either.
  Future<void> _refresh() async {
    ref
      ..invalidate(cardLoaderProvider(_id))
      ..invalidate(statementFeedLoaderProvider(_id))
      ..invalidate(suggestionsLoaderProvider(_id))
      ..invalidate(rewardFeedLoaderProvider(_id))
      ..invalidate(cardInstalmentsLoaderProvider(_id))
      ..invalidate(spentFeedLoaderProvider);
    await ref.read(cardFeedLoaderProvider.notifier).refresh();
  }

  /// Paying a card is a transfer to it, with what is to pay filled in.
  Future<void> _pay(CreditCard card) async {
    final owner = ref.read(workOwnerProvider);
    setState(() => _opening = true);
    var canCome = true;
    try {
      final (owner: _, value: accounts) = await ref.read(accountsLoaderProvider.future);
      // What the phone kept does not say that there is no other account.
      canCome = accounts.fromCache || accounts.inUse.any((account) => account.id != card.id);
    } on ApiFailure {
      // The form asks for them again, and says why they do not come.
    } finally {
      if (mounted) setState(() => _opening = false);
    }
    if (!mounted || !isPageOpen(context) || ref.read(workOwnerProvider) != owner) return;
    if (!canCome) return _sayNoAccount();
    final now = card.toPay;
    final format = ref.read(moneyFormatterProvider).format;
    await moveMoneyInto(
      context,
      card.id,
      amount: now?.amount,
      title: context.t('cards.actions.pay'),
      about: now == null
          ? null
          : context.t(
              (now.daysLeft ?? 0) < 0
                  ? 'cards.pay.text_late'
                  : now.least.amount > 0
                  ? 'cards.pay.text'
                  : 'cards.pay.text_least_paid',
              {
                'amount': format(now.amount),
                'least': format(now.least),
                'date': cardDay(context.strings, now.dueOn, today: todayOnPhone(ref)),
              },
            ),
    );
  }

  Future<void> _sayNoAccount() async {
    final canAdd = ref.read(canProvider('accounts.create'));
    final adds = await showAppSheet<bool>(
      context,
      title: context.t('cards.actions.pay'),
      builder: (context) => OwnerGuard(
        isSheet: true,
        child: EmptyState(
          key: const Key('no-account'),
          message: context.t(canAdd ? 'cards.pay.no_account' : 'cards.pay.no_account_ask'),
          actionLabel: canAdd ? context.t('accounts.add') : null,
          actionIcon: LucideIcons.plus,
          onAction: canAdd ? () => Navigator.of(context).pop(true) : null,
        ),
      ),
    );
    if ((adds ?? false) && mounted) await addAccount(context);
  }

  Future<void> _buy(CreditCard card) => addCardInstalments(context, (
    accountId: card.id,
    firstDay: card.period?.closesOn,
    title: context.t('cards.actions.buy'),
    done: context.t('cards.instalments.added'),
  ));

  @override
  Widget build(BuildContext context) {
    final loaded = ref.watch(shownCardProvider(_id));
    final card = loaded.value?.value;
    return AppPage(
      title: card?.name ?? context.t('nav.cards'),
      onRefresh: _refresh,
      actions: [if (card != null) const EyeAction()],
      bottom: card != null && card.canPay
          ? AppButton(
              key: const Key('card-pay'),
              label: context.t('cards.actions.pay'),
              icon: LucideIcons.arrowLeftRight,
              loading: _opening,
              onPressed: () => _pay(card),
            )
          : null,
      children: [
        if (loaded.error is NotFoundFailure)
          EmptyState(message: context.t('cards.gone'))
        else
          Loading<Loaded<CreditCard>>(
            value: loaded,
            onRetry: () => unawaited(_refresh()),
            builder: (context, loaded) =>
                Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context, loaded)),
          ),
      ],
    );
  }

  List<Widget> _content(BuildContext context, Loaded<CreditCard> loaded) {
    final (value: card, :stale) = loaded;
    final settings = card.settings;
    final sees = ref.watch(canProvider('scheduled.view'));
    final divides = card.canBuy && sees && ref.watch(canProvider('scheduled.create'));
    final bank = cardBank(card);
    return [
      if (stale) OfflineNotice(onRetry: () => unawaited(_refresh())),
      if (bank != null || card.isPrivate)
        Padding(
          padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
          child: Wrap(
            key: const Key('card-bank'),
            spacing: AppSpacing.md,
            children: [
              if (bank != null) Text(bank, style: AppText.body.copyWith(color: AppColors.muted)),
              if (card.isPrivate) const PrivateNote(),
            ],
          ),
        ),
      if (card.isArchived) ...[
        NoticeCard(
          key: const Key('card-archived'),
          icon: LucideIcons.archive,
          message: context.t('cards.archived'),
          actionLabel: ref.watch(canProvider('accounts.view')) ? context.t('cards.to_account') : null,
          onAction: () =>
              Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => AccountScreen(id: card.id))),
        ),
        const SectionGap(),
      ],
      if (settings == null)
        ..._withoutSettings(context, card)
      else ...[
        CardDue(card),
        const SectionGap(),
        if (card.canRecordFee && !stale) CardSuggestions(card),
        CardLimit(card),
        const SectionGap(factor: 1.5),
      ],
      if (sees) CardInstalments(card.id),
      if (divides) ...[
        AppButton(
          key: const Key('card-buy'),
          label: context.t('cards.actions.buy'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.plus,
          onPressed: () => _buy(card),
        ),
        const SectionGap(factor: 1.5),
      ],
      if (settings != null) ...[
        CardStatements(card),
        if (card.period case final period?) CardSpending(card, period),
        if (settings.reward != RewardType.none) CardRewards(card, settings.reward),
        if (card.takesSettings)
          AppButton(
            key: const Key('card-settings'),
            label: context.t('cards.actions.settings'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.settings2,
            onPressed: () => changeCardSettings(context, card.id),
          ),
      ],
    ];
  }

  List<Widget> _withoutSettings(BuildContext context, CreditCard card) => [
    MergeSemantics(
      child: Column(
        key: const Key('card-used'),
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(context.t('cards.limit.used'), style: AppText.heroLabel),
          MoneyText(card.used, style: AppText.heroFigure, sign: MoneySign.none),
        ],
      ),
    ),
    const SectionGap(),
    NoticeCard(
      key: const Key('card-no-settings'),
      icon: LucideIcons.settings2,
      message: context.t(card.takesSettings ? 'cards.settings.first' : 'cards.settings.ask'),
    ),
    if (card.takesSettings) ...[
      const SizedBox(height: AppSpacing.md),
      AppButton(
        key: const Key('card-set-up'),
        label: context.t('cards.list.no_settings'),
        kind: card.canPay ? AppButtonKind.secondary : AppButtonKind.primary,
        onPressed: () => changeCardSettings(context, card.id),
      ),
    ],
    const SectionGap(factor: 1.5),
  ];
}
