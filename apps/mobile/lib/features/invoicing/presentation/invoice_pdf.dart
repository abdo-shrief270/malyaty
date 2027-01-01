import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../../attachments/attachments_feature.dart' show attachmentOpenerProvider;
import '../data/invoicing_api.dart';
import '../domain/invoice.dart';
import 'parts.dart';

/// `INV-0012.pdf`: what the client sees when the file is passed on. A name is no path.
String pdfNameOf(Invoice invoice) =>
    '${(invoice.number ?? 'draft').replaceAll(RegExp(r'[\\/:*?"<>|\u0000-\u001F]'), '-')}.pdf';

/// Gets the PDF of [invoice] and gives it to the app the phone opens such files with. From there it is sent on, printed
/// or saved: an iPhone shows it with the button to share it, Android in the reader somebody has.
class PdfButton extends ConsumerStatefulWidget {
  const PdfButton({super.key, required this.invoice, required this.label, this.kind = AppButtonKind.secondary});

  final Invoice invoice;
  final String label;
  final AppButtonKind kind;

  @override
  ConsumerState<PdfButton> createState() => _PdfButtonState();
}

class _PdfButtonState extends ConsumerState<PdfButton> {
  bool _opening = false;

  Future<void> _open() async {
    final opener = ref.read(attachmentOpenerProvider);
    if (opener == null) return showAppMessage(context, context.t('invoices.pdf.no_open'));
    setState(() => _opening = true);
    String? message;
    try {
      final invoice = widget.invoice;
      final file = await ref.read(invoicingApiProvider).pdf(invoice.id);
      // Left, or another workspace: it is not shown over what is there now.
      if (!mounted || !isPageOpen(context)) return;
      final opened = await opener.open(file.bytes, name: pdfNameOf(invoice), mime: 'application/pdf');
      if (!opened && mounted) message = context.t('attachments.no_app');
    } on ApiFailure catch (failure) {
      if (mounted) message = invoiceFailureMessage(context.strings, failure, written: false);
    } finally {
      if (mounted) setState(() => _opening = false);
    }
    if (message != null && mounted) showAppMessage(context, message);
  }

  @override
  Widget build(BuildContext context) => AppButton(
    label: widget.label,
    kind: widget.kind,
    icon: LucideIcons.fileText,
    loading: _opening,
    onPressed: _open,
  );
}
