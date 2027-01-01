import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/settings/module_names.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../attachments/attachments_feature.dart';
import '../domain/due.dart';
import 'contact_screen.dart';
import 'contacts_providers.dart';
import 'due_form_screen.dart';
import 'due_origins.dart';
import 'parts.dart';
import 'payments_section.dart';
import 'settle_screen.dart';

/// Opens the screen of the due [id]. It needs `dues.view`.
Future<void> openDue(BuildContext context, String id) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => DueScreen(id: id)));

/// One due: what is still owed and to whom, how it came about, its files, and what `can` allows. One that another module
/// made is changed there.
class DueScreen extends StatelessWidget {
  const DueScreen({super.key, required this.id});

  final String id;

  @override
  Widget build(BuildContext context) => OwnerGuard(child: _DuePage(id: id));
}

class _DuePage extends ConsumerStatefulWidget {
  const _DuePage({required this.id});

  final String id;

  @override
  ConsumerState<_DuePage> createState() => _DuePageState();
}

class _DuePageState extends ConsumerState<_DuePage> {
  bool _busy = false;
  Object? _error;

  Future<bool> _reload() => ref.read(dueLoaderProvider(widget.id).notifier).reload();

  Future<bool> _run(Future<void> Function(ContactsChanges changes) write, String done) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await write(ref.read(contactsChangesProvider.notifier));
      if (!mounted) return false;
      showAppMessage(context, done);
      setState(() => _busy = false);
      return true;
    } on ApiFailure catch (failure) {
      if (!mounted) return false;
      setState(() {
        _busy = false;
        _error = failure;
      });
      return false;
    }
  }

  Future<void> _cancel(Due due) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('dues.cancel_title', {'title': due.title}),
      message: context.t('dues.cancel_confirm'),
      confirmLabel: context.t('dues.cancel_yes'),
      cancelLabel: context.t('dues.cancel_no'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    await _run((changes) => changes.saveDue(due.id, {'is_cancelled': true}), context.t('dues.cancelled_done'));
  }

  Future<void> _removePayment(Due due, DuePayment payment) => removeDuePayment(
    context,
    payment,
    (title) => _run((changes) => changes.removePayment(due.id, payment.id), title),
  );

  Future<void> _reopen(Due due) =>
      _run((changes) => changes.saveDue(due.id, {'is_cancelled': false}), context.t('dues.reopened'));

  Future<void> _delete(Due due) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('dues.delete_title'),
      message: context.t('dues.delete_confirm'),
      confirmLabel: context.t('dues.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    final deleted = await _run((changes) => changes.deleteDue(due.id), context.t('dues.deleted'));
    if (deleted && mounted) closePage(context);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(dueProvider(widget.id), (before, now) {
      // Deleted by somebody else: the lists behind this screen still name it.
      if (now.error is NotFoundFailure && before?.error is! NotFoundFailure) {
        // Not while the providers are at it: the same answer may be loading the lists again right now.
        scheduleMicrotask(() {
          if (mounted) ref.read(contactsChangesProvider.notifier).gone(widget.id);
        });
      }
    });
    final loaded = ref.watch(dueProvider(widget.id));
    return AppPage(
      title: context.t('dues.one'),
      onRefresh: _reload,
      actions: [if (loaded.hasValue) const EyeAction()],
      children: [
        Loading<Loaded<Due>>(
          value: loaded,
          onRetry: () => ref.invalidate(dueLoaderProvider(widget.id)),
          builder: (context, loaded) =>
              Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context, loaded)),
        ),
      ],
    );
  }

  List<Widget> _content(BuildContext context, Loaded<Due> loaded) {
    final (value: due, :stale) = loaded;
    final strings = context.strings;
    final contact = due.contact;
    Widget money(String label, Money amount) => RecordRow(
      title: context.t(label),
      onTap: null,
      amount: MoneyText(amount, sign: MoneySign.none),
    );
    return [
      if (stale) OfflineNotice(onRetry: () => unawaited(_reload())),
      _OriginNotice(due),
      Text(dueSentence(strings, due), style: AppText.heroLabel),
      DueFigure(due, style: AppText.heroFigure),
      Text(due.title, style: AppText.rowTitle),
      ...dueStatus(context, due),
      if (due.canSettle) ...[
        const SectionGap(),
        AppButton(
          key: const Key('due-settle'),
          label: context.t('dues.pay.${due.direction.name}'),
          icon: due.direction == DueDirection.receivable ? LucideIcons.arrowDownLeft : LucideIcons.arrowUpRight,
          onPressed: _busy ? null : () => settleDue(context, due),
        ),
      ],
      const SectionGap(),
      AppListCard(
        children: [
          if (due.settled.amount != 0) money('dues.paid', due.settled),
          if (due.waiting case final waiting? when waiting.amount != 0) money('dues.waiting', waiting),
          if (due.left.amount != 0) money('dues.left', due.left),
          money('dues.amount', due.amount),
          AppListRow(
            title: context.t('dues.day'),
            caption: due.dueOn == null ? context.t('dues.day_none') : formatIsoDay(strings, due.dueOn!),
          ),
          AppListRow(
            key: const Key('due-contact'),
            title: context.t('dues.contact'),
            caption: contact.name,
            chevron: ref.watch(canProvider('contacts.view')),
            onTap: ref.watch(canProvider('contacts.view')) ? () => openContact(context, contact.id) : null,
          ),
          if (due.hasOrigin || due.kind != DueKind.other)
            AppListRow(
              title: context.t('dues.origin'),
              caption: context.t(due.kind == DueKind.other ? 'dues.origin_other' : 'dues.kind.${due.kind.api}'),
            ),
          if (due.notes case final notes?) AppListRow(title: context.t('dues.notes'), caption: notes),
        ],
      ),
      if (due.payments.isNotEmpty) ...[
        const SectionGap(),
        PaymentsSection(due: due, onRemove: _busy ? null : (payment) => _removePayment(due, payment)),
      ],
      const SectionGap(),
      AttachmentsSection(
        recordType: 'due',
        recordId: due.id,
        attachments: due.attachments,
        canChange: due.canUpdate,
        onReload: _reload,
      ),
      const SectionGap(),
      ContactsError(_error),
      if (due.canUpdate)
        AppButton(
          key: const Key('due-edit'),
          label: context.t('dues.edit'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.pencil,
          onPressed: _busy
              ? null
              : () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => DueFormScreen(due: due))),
        ),
      if (due.canCancel) ...[
        const SizedBox(height: AppSpacing.sm),
        due.isCancelled
            ? AppButton(
                key: const Key('due-reopen'),
                label: context.t('dues.reopen'),
                kind: AppButtonKind.secondary,
                icon: LucideIcons.rotateCcw,
                onPressed: _busy ? null : () => _reopen(due),
              )
            : AppButton(
                key: const Key('due-cancel'),
                label: context.t('dues.cancel'),
                kind: AppButtonKind.secondary,
                icon: LucideIcons.ban,
                onPressed: _busy ? null : () => _cancel(due),
              ),
      ],
      if (due.canDelete) ...[
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('due-delete'),
          label: context.t('dues.delete'),
          kind: AppButtonKind.danger,
          icon: LucideIcons.trash2,
          onPressed: _busy ? null : () => _delete(due),
        ),
      ],
    ];
  }
}

/// Says that the due belongs to another record, and leads there where a feature knows the way and the member may see it.
/// A loan is changed here, and only its own page says how it was recorded: without the way there nothing is said.
class _OriginNotice extends ConsumerWidget {
  const _OriginNotice(this.due);

  final Due due;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final isLoan = !due.hasOrigin && due.kind == DueKind.loan;
    final origin = ref.watch(dueOriginsProvider)[isLoan ? due.kind.api : due.originType];
    final id = isLoan ? due.id : due.originId;
    final leads = origin != null && id != null && ref.watch(canProvider(origin.permission));
    if (isLoan ? !leads : !due.hasOrigin) return const SizedBox.shrink();
    // What to do is for whoever may.
    final mayChange = ref.watch(canProvider('dues.update'));
    final module = origin?.permission.split('.').first;
    final isOff = module != null && (ref.watch(capabilitiesProvider).value?.isOff(module) ?? false);
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section),
      child: NoticeCard(
        key: const Key('due-origin'),
        icon: LucideIcons.link,
        message: [
          context.t(switch (isLoan) {
            true => mayChange ? 'dues.origin.loan' : 'dues.origin.loan_only',
            false => mayChange ? 'dues.origin_help' : 'dues.origin_only',
          }),
          if (mayChange && isOff)
            context.t('features.switch_on_first', {'module': moduleName(context.strings, module)}),
        ].join(' '),
        actionLabel: leads ? context.t(origin.labelKey) : null,
        onAction: leads ? () => origin.open(context, id) : null,
      ),
    );
  }
}
