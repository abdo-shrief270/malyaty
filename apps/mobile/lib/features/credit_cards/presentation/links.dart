import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountType, accountExtrasProvider;
import 'card_screen.dart';

/// Puts the way to its card on the screen of an account that is one.
void addCardLink(WidgetRef ref) => ref
    .read(accountExtrasProvider.notifier)
    .add((_, account) => account.type == AccountType.creditCard ? _ToCard(account.id) : const SizedBox.shrink());

class _ToCard extends ConsumerWidget {
  const _ToCard(this.id);

  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) => ref.watch(canProvider('credit_cards.view'))
      ? Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.section),
          child: AppButton(
            key: const Key('to-card'),
            label: context.t('cards.open'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.creditCard,
            onPressed: () => openCard(context, id),
          ),
        )
      : const SizedBox.shrink();
}
