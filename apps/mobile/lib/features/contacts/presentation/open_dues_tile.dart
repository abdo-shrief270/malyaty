import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/due.dart';
import 'contacts_providers.dart';
import 'due_form_screen.dart';
import 'dues_screen.dart';

/// The home widgets `dues_receivable` and `dues_payable`: what others still owe, or what is owed to them, and how much of
/// it is late. A tap opens those amounts.
class OpenDuesTile extends ConsumerWidget {
  const OpenDuesTile(this.direction, {super.key});

  final DueDirection direction;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(openDuesProvider(direction));
    final dues = loaded.value;
    final failed = dues == null && !loaded.isLoading;
    return StatTile(
      key: ValueKey(openDuesKey(direction)),
      label: context.t('home.widget.${openDuesKey(direction)}'),
      onTap: failed
          ? () => ref.invalidate(openDuesLoaderProvider)
          : () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => DuesScreen(direction: direction))),
      child: failed
          ? Text(context.t('dues.tile.failed'), style: AppText.caption)
          : dues == null
          ? Semantics(
              label: context.t('common.loading'),
              child: const Padding(
                padding: EdgeInsetsDirectional.symmetric(vertical: AppSpacing.xs),
                child: SkeletonBlock(height: 22, width: 90, radius: AppRadius.nav),
              ),
            )
          : _Figures(dues),
    );
  }
}

class _Figures extends ConsumerWidget {
  const _Figures(this.dues);

  final OpenDues dues;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final formatter = ref.watch(moneyFormatterProvider);
    final hidden = ref.watch(balanceHiddenProvider);
    final missing = dues.unconverted.map(formatter.currencyLabel).join(context.t('common.list_separator'));
    Widget words(String text) => Text(text, style: AppText.status.copyWith(color: AppColors.attention));
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        if (dues.hasTotal)
          Row(
            children: [
              if (dues.isConverted)
                const ExcludeSemantics(
                  child: Padding(
                    padding: EdgeInsetsDirectional.only(end: AppSpacing.xs),
                    child: Text('≈', style: AppText.caption),
                  ),
                ),
              Flexible(child: MoneyText(dues.remaining, style: AppText.statFigure)),
            ],
          ),
        if (dues.lateCount > 0)
          words(
            // Of what has no rate only the number is known, and hidden amounts are not told.
            dues.late.amount == 0 || hidden
                ? context.t('dues.tile.late_count', {'count': dues.lateCount})
                : context.t('dues.tile.late', {'amount': formatter.format(dues.late).replaceAll(' ', '\u00A0')}),
          ),
        if (missing.isNotEmpty)
          words(context.t(dues.hasTotal ? 'dues.tile.missing' : 'dues.tile.no_total', {'currencies': missing})),
      ],
    );
  }
}

/// The quick action `dues.receivable`: somebody owes the user. It says so once it is recorded.
Future<void> addOwedToYou(BuildContext context, WidgetRef ref) async {
  // Somebody is chosen for it.
  if (!ref.read(canProvider('contacts.view'))) return showAppMessage(context, context.t('dues.needs_contacts'));
  final messages = LateMessages(context);
  final saved = await addDue(context);
  if (saved != null) messages.say(messages.strings.t('dues.added'));
}
