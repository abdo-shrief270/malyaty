import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryKind, pickCategory, pickTags;
import '../../contacts/contacts_feature.dart' show pickContact;
import '../domain/transaction.dart';
import 'parts.dart';

/// What can be done to many. Its [api] is the API's value.
enum _Many {
  category('set_category', LucideIcons.shapes),
  contact('set_contact', LucideIcons.contact),
  addTags('add_tags', LucideIcons.tags),
  removeTags('remove_tags', LucideIcons.eraser),
  post('post', LucideIcons.check),
  submit('submit', LucideIcons.clock),
  cancel('void', LucideIcons.ban),
  delete('delete', LucideIcons.trash2);

  const _Many(this.api, this.icon);

  final String api;
  final IconData icon;
}

/// Asks what to do with [entries] and for what that needs. Returns the change as `POST /transactions/bulk` takes it,
/// without the ids, or null when the user thought better of it. What none of them allows is not offered; what only some
/// allow is, and the API says which do not.
Future<Json?> askForMany(BuildContext context, List<Transaction> entries) async {
  final action = await showAppSheet<_Many>(
    context,
    title: context.t('transactions.many.what'),
    builder: (_) => OwnerGuard(isSheet: true, child: _Actions(entries: entries)),
  );
  if (action == null || !context.mounted) return null;
  final details = await _details(context, action, entries);
  return details == null ? null : {'action': action.api, ...details};
}

Future<Json?> _details(BuildContext context, _Many action, List<Transaction> entries) => switch (action) {
  _Many.category => _category(context, _kindOf(entries)!),
  _Many.contact => _contact(context),
  _Many.addTags || _Many.removeTags => _tags(context),
  _Many.post => _sure(context, 'post', entries.length),
  _Many.submit => Future.value(const {}),
  _Many.cancel => _reason(context, count: entries.length),
  _Many.delete => _sure(context, 'delete', entries.length, danger: true),
};

/// Categories are of one kind: the one all of [entries] have, or null.
CategoryKind? _kindOf(List<Transaction> entries) {
  final kinds = {for (final entry in entries) entry.type.categoryKind};
  return kinds.length == 1 ? kinds.first : null;
}

Future<Json?> _category(BuildContext context, CategoryKind kind) async {
  final picked = await pickCategory(context, kind: kind, currentId: '', allowNone: true);
  return picked == null ? null : {'category_id': picked.category?.id};
}

Future<Json?> _contact(BuildContext context) async {
  final picked = await pickContact(context, allowNone: true);
  return picked == null ? null : {'contact_id': picked.contact?.id};
}

Future<Json?> _tags(BuildContext context) async {
  final picked = await pickTags(context);
  if (picked == null || picked.isEmpty) return null;
  if (picked.length > maxTags) {
    if (context.mounted) showAppMessage(context, context.t('transactions.tags_limit', {'count': maxTags}));
    return null;
  }
  return {
    'tag_ids': [for (final tag in picked) tag.id],
  };
}

Future<Json?> _sure(BuildContext context, String what, int count, {bool danger = false}) async {
  final confirmed = await showAppConfirm(
    context,
    title: context.t('transactions.many.${what}_title'),
    message: context.t('transactions.many.${what}_help', {'count': count}),
    confirmLabel: context.t('transactions.$what'),
    danger: danger,
  );
  return confirmed ? const {} : null;
}

Future<Json?> _reason(BuildContext context, {required int count}) async {
  final reason = await askForReason(context, count: count);
  return reason == null ? null : {'reason': reason};
}

/// Asks why one transaction, or [count] of them, is cancelled. Null when the user keeps it.
Future<String?> askForReason(BuildContext context, {int count = 1}) => showAppSheet<String>(
  context,
  title: context.t(count == 1 ? 'transactions.cancel_title' : 'transactions.many.cancel_title'),
  builder: (_) => OwnerGuard(isSheet: true, child: _Reason(count: count)),
);

class _Actions extends ConsumerWidget {
  const _Actions({required this.entries});

  final List<Transaction> entries;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final seesCategories = ref.watch(canProvider('categories.view'));
    final seesContacts = ref.watch(canProvider('contacts.view'));
    final kind = _kindOf(entries);
    bool any(bool Function(Transaction entry) can) => entries.any(can);
    final canUpdate = any((entry) => entry.canUpdate);
    final offered = [
      if (seesCategories && any((entry) => entry.canUpdate && !entry.isTransfer)) _Many.category,
      if (seesContacts && canUpdate) _Many.contact,
      if (seesCategories && canUpdate) ...[_Many.addTags, _Many.removeTags],
      if (any((entry) => entry.canPost)) _Many.post,
      if (any((entry) => entry.canSubmit)) _Many.submit,
      if (any((entry) => entry.canVoid)) _Many.cancel,
      if (any((entry) => entry.canDelete)) _Many.delete,
    ];
    if (offered.isEmpty) return EmptyState(message: context.t('transactions.many.nothing'));
    return AppListCard(
      children: [
        for (final action in offered)
          if (action == _Many.category && kind == null)
            AppListRow(
              key: ValueKey('many-${action.name}'),
              leading: Icon(action.icon, color: AppColors.muted),
              title: context.t('transactions.many.${action.name}'),
              caption: context.t('transactions.many.one_kind'),
              faded: true,
            )
          else
            AppListRow(
              key: ValueKey('many-${action.name}'),
              leading: Icon(action.icon, color: AppColors.primaryStrong),
              title: context.t('transactions.many.${action.name}'),
              onTap: () => Navigator.of(context).pop(action),
            ),
      ],
    );
  }
}

class _Reason extends StatefulWidget {
  const _Reason({required this.count});

  final int count;

  @override
  State<_Reason> createState() => _ReasonState();
}

class _ReasonState extends State<_Reason> {
  final _reason = TextEditingController();
  bool _isMissing = false;

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  void _send() {
    final reason = _reason.text.trim();
    if (reason.isEmpty) return setState(() => _isMissing = true);
    Navigator.of(context).pop(reason);
  }

  @override
  Widget build(BuildContext context) {
    final many = widget.count > 1;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          many
              ? context.t('transactions.many.cancel_help', {'count': widget.count})
              : context.t('transactions.cancel_help'),
          style: AppText.body,
        ),
        const SizedBox(height: AppSpacing.lg),
        AppTextField(
          key: const Key('cancel-reason'),
          controller: _reason,
          label: context.t('transactions.cancel_reason'),
          hint: context.t('transactions.cancel_reason_hint'),
          error: _isMissing ? context.t('validation.required') : null,
          inputFormatters: [LengthLimitingTextInputFormatter(maxDescription)],
          textInputAction: TextInputAction.done,
          onChanged: (_) => setState(() => _isMissing = false),
          onSubmitted: (_) => _send(),
        ),
        const SizedBox(height: AppSpacing.lg),
        AppButton(
          key: const Key('cancel-confirm'),
          label: context.t(many ? 'transactions.many.cancel' : 'transactions.cancel'),
          kind: AppButtonKind.danger,
          onPressed: _send,
        ),
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          label: context.t('transactions.cancel_no'),
          kind: AppButtonKind.text,
          onPressed: () => Navigator.of(context).pop(),
        ),
      ],
    );
  }
}
