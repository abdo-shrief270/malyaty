import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/feature.dart';
import '../../../app/settings/module_names.dart';
import '../../../core/api/json.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountScreen;
import '../../contacts/contacts_feature.dart' show openContact, openDue;
import '../../invoicing/invoicing_feature.dart' show openInvoice;
import '../../projects/projects_feature.dart' show openProject;
import '../../scheduled/scheduled_feature.dart' show openScheduledItem;
import '../../time_tracking/time_tracking_feature.dart' show openTime;
import '../../transactions/transactions_feature.dart' show openTransaction;
import '../domain/conversation.dart';

/// Opens what a card made or changed, or null when this app has no screen for it. A type that a newer API names is one of
/// those.
VoidCallback? linkAction(BuildContext context, RecordLink? link) => switch (link) {
  (type: 'transaction', :final id) => () => openTransaction(context, id),
  (type: 'account', :final id) => () => Navigator.of(
    context,
  ).push(MaterialPageRoute<void>(builder: (_) => AccountScreen(id: id))),
  (type: 'contact', :final id) => () => openContact(context, id),
  (type: 'due', :final id) => () => openDue(context, id),
  (type: 'project', :final id) => () => openProject(context, id),
  (type: 'invoice', :final id) => () => openInvoice(context, id),
  (type: 'scheduled', :final id) => () => openScheduledItem(context, id),
  // Hours have no page of their own, only the list.
  (type: 'time_entry', id: _) => () => openTime(context),
  _ => null,
};

/// Something Claude prepared, to approve with one tap. Once it is decided, one line stays.
class CardView extends ConsumerWidget {
  const CardView({
    super.key,
    required this.action,
    required this.onConfirm,
    required this.onDismiss,
    this.busy = false,
    this.enabled = true,
    this.failure,
  });

  final AssistantAction action;
  final VoidCallback onConfirm;
  final VoidCallback onDismiss;

  /// This one is being decided.
  final bool busy;
  final bool enabled;

  /// Why the last tap did nothing.
  final Object? failure;

  @override
  Widget build(BuildContext context, WidgetRef ref) => action.isOpen ? _open(context, ref) : _closed(context);

  Widget _closed(BuildContext context) {
    final card = action.card;
    final (icon, color, words) = switch (action.status) {
      ActionStatus.done => (LucideIcons.circleCheck, AppColors.positive, card.done),
      ActionStatus.dismissed => (
        LucideIcons.x,
        AppColors.muted,
        context.t(card.isDanger ? 'assistant.card.kept' : 'assistant.card.dismissed'),
      ),
      _ => (LucideIcons.circleAlert, AppColors.danger, context.t('assistant.card.failed')),
    };
    final features = card.featureKeys.map((key) => moduleName(context.strings, key));
    final name = card.summary == null && features.isNotEmpty
        ? features.join(context.t('common.list_separator'))
        : card.name;
    final open = action.status == ActionStatus.done ? linkAction(context, card.link) : null;
    final error = action.error;
    return AppCard(
      key: ValueKey('card-${action.status.name}'),
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.lg, vertical: AppSpacing.sm),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            spacing: AppSpacing.md,
            children: [
              Icon(icon, size: 20, color: color),
              Expanded(
                child: ConstrainedBox(
                  constraints: const BoxConstraints(minHeight: AppSpacing.touch),
                  child: Align(
                    alignment: AlignmentDirectional.centerStart,
                    heightFactor: 1,
                    child: Text.rich(
                      TextSpan(
                        style: AppText.body,
                        children: [
                          TextSpan(
                            text: words,
                            style: TextStyle(fontWeight: FontWeight.w600, color: color),
                          ),
                          const TextSpan(text: ' · '),
                          TextSpan(text: isolated(name)),
                        ],
                      ),
                    ),
                  ),
                ),
              ),
              if (open != null)
                TextButton(
                  key: const Key('card-open'),
                  onPressed: open,
                  child: Text(
                    context.t('assistant.card.open'),
                    semanticsLabel: context.t('assistant.card.open_named', {'name': name}),
                  ),
                ),
            ],
          ),
          if (card.amount case final amount?)
            Padding(
              padding: const EdgeInsetsDirectional.only(start: 20 + AppSpacing.md, bottom: AppSpacing.xs),
              child: MoneyText(amount, sign: MoneySign.none),
            ),
          if (error != null) Text(error, style: AppText.caption),
        ],
      ),
    );
  }

  Widget _open(BuildContext context, WidgetRef ref) {
    final card = action.card;
    final isUnseen = card.hasMoney && ref.watch(balanceHiddenProvider);
    final note = card.note;
    final failure = this.failure;
    return AppCard(
      key: const Key('card'),
      padding: const EdgeInsetsDirectional.all(AppSpacing.lg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            spacing: AppSpacing.md,
            children: [
              _CardIcon(card),
              Expanded(
                child: Semantics(header: true, child: Text(card.title, style: AppText.rowTitle)),
              ),
            ],
          ),
          if (card.amount case final amount?)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
              child: Align(
                alignment: AlignmentDirectional.centerStart,
                child: MoneyText(
                  amount,
                  key: const Key('card-amount'),
                  style: AppText.pageTitle,
                  sign: card.isIncoming ? MoneySign.incoming : MoneySign.none,
                ),
              ),
            ),
          const SizedBox(height: AppSpacing.sm),
          for (final (index, row) in card.rows.indexed) ...[if (index > 0) const Divider(), _Row(row)],
          if (note != null)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
              child: Text(note, style: AppText.caption),
            ),
          if (failure != null)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
              child: Semantics(
                liveRegion: true,
                child: Text(
                  failureMessage(context.strings, failure),
                  key: const Key('card-failure'),
                  style: AppText.body.copyWith(color: AppColors.attention),
                ),
              ),
            ),
          const SizedBox(height: AppSpacing.md),
          Row(
            spacing: AppSpacing.sm,
            children: [
              Expanded(
                // Nobody approves an amount they cannot see.
                child: isUnseen
                    ? AppButton(
                        key: const Key('card-show'),
                        label: context.t('privacy.show_balances'),
                        icon: LucideIcons.eye,
                        onPressed: () => ref.read(balanceHiddenProvider.notifier).toggle(),
                      )
                    : AppButton(
                        key: const Key('card-confirm'),
                        label: card.button,
                        kind: card.isDanger ? AppButtonKind.danger : AppButtonKind.primary,
                        icon: card.isDanger ? null : LucideIcons.check,
                        loading: busy,
                        onPressed: enabled ? onConfirm : null,
                      ),
              ),
              AppButton(
                key: const Key('card-dismiss'),
                label: context.t(card.isDanger ? 'assistant.card.keep' : 'common.cancel'),
                kind: AppButtonKind.secondary,
                expand: false,
                onPressed: enabled && !busy ? onDismiss : null,
              ),
            ],
          ),
        ],
      ),
    );
  }
}

/// [text] in its own direction inside a sentence of another: a name in Arabic on an English line.
String isolated(String text) => '\u2068$text\u2069';

class _CardIcon extends ConsumerWidget {
  const _CardIcon(this.card);

  final ActionCard card;

  @override
  Widget build(BuildContext context, WidgetRef ref) => ExcludeSemantics(
    child: Container(
      width: 40,
      height: 40,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        color: card.isDanger ? AppColors.ground : AppColors.primarySoft,
        shape: BoxShape.circle,
      ),
      child: Icon(
        ref.watch(featuresProvider).icon(card.icon),
        size: 20,
        color: card.isDanger ? AppColors.danger : AppColors.primaryStrong,
      ),
    ),
  );
}

class _Row extends StatelessWidget {
  const _Row(this.row);

  final CardRow row;

  @override
  Widget build(BuildContext context) => ConstrainedBox(
    constraints: const BoxConstraints(minHeight: 42),
    child: Padding(
      padding: const EdgeInsetsDirectional.symmetric(vertical: 6),
      child: Row(
        mainAxisAlignment: MainAxisAlignment.spaceBetween,
        spacing: AppSpacing.md,
        children: [
          Flexible(flex: 2, child: Text(row.label, style: AppText.caption)),
          Flexible(
            flex: 3,
            child: Wrap(
              alignment: WrapAlignment.end,
              crossAxisAlignment: WrapCrossAlignment.center,
              spacing: AppSpacing.sm,
              children: [
                if (row.was case final was?)
                  _Named(
                    name: context.t('assistant.card.before'),
                    child: _Value(type: row.type, value: was, isOld: true),
                  ),
                _Named(
                  name: row.was == null ? null : context.t('assistant.card.after'),
                  child: switch (row.value) {
                    null => Text(context.t('assistant.card.nothing'), style: _Value.style, textAlign: TextAlign.end),
                    final value => _Value(type: row.type, value: value),
                  },
                ),
              ],
            ),
          ),
        ],
      ),
    ),
  );
}

/// Says "before" and "after" to who cannot see the line through the old value.
class _Named extends StatelessWidget {
  const _Named({required this.name, required this.child});

  final String? name;
  final Widget child;

  @override
  Widget build(BuildContext context) => name == null
      ? child
      : MergeSemantics(
          child: Semantics(label: name, child: child),
        );
}

/// A value on a card, shown by its kind.
class _Value extends StatelessWidget {
  const _Value({required this.type, required this.value, this.isOld = false});

  final String type;
  final Object value;
  final bool isOld;

  static final style = AppText.body.copyWith(fontWeight: FontWeight.w600);
  static final _oldStyle = AppText.body.copyWith(color: AppColors.muted, decoration: TextDecoration.lineThrough);

  @override
  Widget build(BuildContext context) {
    final style = isOld ? _oldStyle : _Value.style;
    final value = this.value;
    if (value is Map<String, dynamic>) return MoneyText(Money.fromJson(asJson(value)), style: style);
    final text = '$value';
    return Text(
      isolated(switch (type) {
        'date' => formatIsoDay(context.strings, text),
        'feature' => moduleName(context.strings, text),
        _ => text,
      }),
      style: style,
      textAlign: TextAlign.end,
    );
  }
}

/// The number that answers a question, with what it is made of.
class FigureView extends StatelessWidget {
  const FigureView(this.figure, {super.key});

  final ChatFigure figure;

  @override
  Widget build(BuildContext context) => AppCard(
    padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.lg, vertical: AppSpacing.md),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(figure.title, style: AppText.caption),
        if (figure.amount case final amount?)
          MoneyText(amount, style: AppText.pageTitle.copyWith(fontSize: 34, fontWeight: FontWeight.w800)),
        for (final (index, row) in figure.rows.indexed) ...[
          if (index > 0) const Divider(),
          ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 52),
            child: Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              spacing: AppSpacing.md,
              children: [
                Flexible(
                  flex: 3,
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(row.label, style: AppText.rowTitle),
                      if (row.detail case final detail?) Text(detail, style: AppText.caption),
                    ],
                  ),
                ),
                Flexible(flex: 2, child: MoneyText(row.amount)),
              ],
            ),
          ),
        ],
      ],
    ),
  );
}
