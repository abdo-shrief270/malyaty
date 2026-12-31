import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountType;
import '../../currency/currency_feature.dart' show AmountField, pickCurrency;
import '../domain/draft.dart';
import 'onboarding_controller.dart';
import 'parts.dart';

const _gap = SizedBox(height: 10);

class PurposeQuestion extends ConsumerWidget {
  const PurposeQuestion({super.key, required this.onPicked});

  final ValueChanged<Purpose> onPicked;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final chosen = ref.watch(onboardingProvider.select((draft) => draft.purpose));
    return Column(
      children: [
        for (final purpose in Purpose.values) ...[
          if (purpose != Purpose.values.first) _gap,
          AnswerTile(
            key: ValueKey('purpose-${purpose.name}'),
            icon: purposeIcon(purpose),
            title: context.t('onboarding.purpose.${purpose.name}'),
            text: context.t('onboarding.purpose.${purpose.name}_text'),
            marked: purpose == chosen,
            onTap: () => onPicked(purpose),
          ),
        ],
      ],
    );
  }
}

class NameQuestion extends ConsumerStatefulWidget {
  const NameQuestion({super.key, required this.checked, required this.onSubmitted});

  final bool checked;
  final VoidCallback onSubmitted;

  @override
  ConsumerState<NameQuestion> createState() => _NameQuestionState();
}

class _NameQuestionState extends ConsumerState<NameQuestion> {
  late final _name = TextEditingController(text: ref.read(onboardingProvider).name);

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AppTextField(
    key: const Key('welcome-name'),
    controller: _name,
    label: context.t('onboarding.name.label'),
    error: widget.checked && ref.watch(onboardingProvider).name.trim().isEmpty
        ? context.t('onboarding.name.missing')
        : null,
    maxLength: 100,
    textInputAction: TextInputAction.done,
    onChanged: ref.read(onboardingProvider.notifier).setName,
    onSubmitted: (_) => widget.onSubmitted(),
  );
}

class AccountsQuestion extends ConsumerWidget {
  const AccountsQuestion({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final accounts = ref.watch(onboardingProvider).accounts;
    String? hint(AccountTile tile) {
      // What Claude read has names of its own.
      final names = [
        for (final account in accounts)
          if (account.tile == tile) ?account.name,
      ];
      if (names.isNotEmpty) return names.join(context.t('common.list_separator'));
      return switch (tile) {
        AccountTile.wallet => context.t('onboarding.accounts.wallet_hint'),
        AccountTile.foreign => context.t('onboarding.accounts.foreign_hint'),
        _ => null,
      };
    }

    return Column(
      children: [
        for (final tile in AccountTile.values) ...[
          if (tile != AccountTile.values.first) _gap,
          AnswerTile(
            key: ValueKey('account-${tile.key}'),
            icon: tileIcon(tile),
            title: context.t('onboarding.accounts.${tile.key}'),
            text: hint(tile),
            chosen: accounts.any((account) => account.tile == tile),
            onTap: () => ref.read(onboardingProvider.notifier).toggle(tile),
          ),
        ],
      ],
    );
  }
}

class CurrencyQuestion extends ConsumerWidget {
  const CurrencyQuestion({super.key, required this.onPicked});

  final ValueChanged<String> onPicked;

  static const _likely = ['EGP', 'SAR', 'AED', 'KWD', 'USD', 'EUR'];

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final draft = ref.watch(onboardingProvider);
    // The one of the user's own country is always among them.
    final codes = _likely.contains(draft.usual) ? _likely : [draft.usual, ..._likely.take(_likely.length - 1)];
    final other = codes.contains(draft.main) ? null : draft.main;
    String name(String code) => context.strings.maybe('currency.$code') ?? code;

    AnswerTile tile(String code) => AnswerTile(
      key: ValueKey('currency-$code'),
      title: code,
      text: name(code),
      marked: code == draft.main,
      onTap: () => onPicked(code),
    );

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (var i = 0; i < codes.length; i += 2) ...[
          IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Expanded(child: tile(codes[i])),
                const SizedBox(width: 10),
                Expanded(child: tile(codes[i + 1])),
              ],
            ),
          ),
          _gap,
        ],
        AnswerTile(
          key: const Key('currency-other'),
          title: context.t('onboarding.currency.other'),
          text: other == null ? null : name(other),
          marked: other != null,
          onTap: () async {
            final picked = await pickCurrency(context, current: other, exclude: {...codes});
            if (picked != null && context.mounted) onPicked(picked.code);
          },
        ),
      ],
    );
  }
}

/// How much is in each account. A round number is enough, and an empty field starts at zero.
class BalancesQuestion extends ConsumerWidget {
  const BalancesQuestion({super.key, required this.checked, required this.unreadable, required this.onSkip});

  /// Somebody pressed "next": text that is no amount says so.
  final bool checked;

  /// The accounts whose field holds text that is no amount, kept up to date here.
  final Set<int> unreadable;
  final VoidCallback onSkip;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final draft = ref.watch(onboardingProvider);
    final answers = ref.read(onboardingProvider.notifier);

    Future<void> chooseCurrency(DraftAccount account) async {
      final current = draft.currencyOf(account);
      final picked = await pickCurrency(context, current: current, exclude: {draft.main});
      if (picked != null && context.mounted) answers.setAccountCurrency(account.id, picked.code);
    }

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final account in draft.accounts) ...[
          AmountField(
            key: ValueKey('balance-${account.id}'),
            label: context.t(
              account.type == AccountType.creditCard ? 'onboarding.balances.owed' : 'onboarding.balances.field',
              {'account': accountNameIn(context.strings, draft, account)},
            ),
            currency: draft.currencyOf(account),
            initialAmount: account.amount,
            emptyIsZero: true,
            textInputAction: account == draft.accounts.last ? TextInputAction.done : TextInputAction.next,
            onCurrencyTap: account.isForeign ? () => chooseCurrency(account) : null,
            error: checked && unreadable.contains(account.id) ? context.t('onboarding.balances.invalid') : null,
            onChanged: (money) {
              money == null ? unreadable.add(account.id) : unreadable.remove(account.id);
              // The field gives 0 when it is empty, which is where an account starts anyway.
              answers.setAmount(account.id, money?.amount == 0 ? null : money?.amount, isReadable: money != null);
            },
          ),
          if (account.belowZero case final belowZero?)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
              child: AppListCard(
                children: [
                  AppSwitchRow(
                    key: ValueKey('below-zero-${account.id}'),
                    title: context.t('onboarding.balances.below_zero'),
                    value: belowZero,
                    onChanged: (value) => answers.setBelowZero(account.id, value),
                  ),
                ],
              ),
            ),
          const SizedBox(height: AppSpacing.lg),
        ],
        AppButton(
          key: const Key('welcome-skip'),
          label: context.t('onboarding.balances.skip'),
          kind: AppButtonKind.secondary,
          onPressed: onSkip,
        ),
      ],
    );
  }
}
