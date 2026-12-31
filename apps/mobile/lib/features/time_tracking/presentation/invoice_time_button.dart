import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart';
import '../../transactions/transactions_feature.dart' show OwnerGuard;
import '../data/time_api.dart';
import '../domain/worked.dart';

/// Opens a new invoice with the time that is on none yet. An invoice is for one client, so with time on several projects
/// it asks which. Shown to whoever may make invoices, where the workspace has them.
class InvoiceTimeButton extends ConsumerStatefulWidget {
  const InvoiceTimeButton({super.key, required this.minutes, this.projectId, required this.bill});

  final int minutes;
  final String? projectId;
  final BillWork bill;

  @override
  ConsumerState<InvoiceTimeButton> createState() => _InvoiceTimeButtonState();
}

class _InvoiceTimeButtonState extends ConsumerState<InvoiceTimeButton> {
  bool _busy = false;
  Object? _error;

  Future<void> _start() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final id = widget.projectId ?? await _which();
      if (id == null || !mounted) return;
      final project = await ref.read(projectsApiProvider).project(id);
      if (mounted && isPageOpen(context)) widget.bill(context, project: project, withTime: true);
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<String?> _which() async {
    final found = openByProject(await ref.read(timeApiProvider).toInvoice());
    if (found.length == 1) return found.single.project.id;
    if (!mounted || !isPageOpen(context)) return null;
    // Now it waits for the person.
    setState(() => _busy = false);
    return showAppSheet<String>(
      context,
      title: context.t('time.which.title'),
      builder: (context) => OwnerGuard(
        isSheet: true,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(
              context.t(found.isEmpty ? 'time.which.none' : 'time.which.text'),
              style: AppText.body.copyWith(color: AppColors.muted),
            ),
            if (found.isNotEmpty) ...[
              const SizedBox(height: AppSpacing.md),
              AppListCard(
                children: [
                  for (final (:project, :minutes) in found)
                    AppListRow(
                      key: ValueKey('invoice-time-${project.id}'),
                      title: project.name,
                      caption: duration(context.strings, minutes),
                      onTap: () => Navigator.of(context).pop(project.id),
                    ),
                ],
              ),
            ],
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      WorkError(_error, tried: WorkTried.load),
      AppButton(
        key: const Key('time-invoice'),
        label: context.t('time.invoice', {'time': duration(context.strings, widget.minutes)}),
        kind: AppButtonKind.secondary,
        icon: LucideIcons.filePlus,
        loading: _busy,
        onPressed: _busy ? null : _start,
      ),
    ],
  );
}
