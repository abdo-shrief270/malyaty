import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/feature.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../attachments/attachments_feature.dart' show attachmentImageProvider, thumbnailSide;
import '../../projects/projects_feature.dart' show isolate;
import '../../transactions/transactions_feature.dart' show EyeAction, OwnerGuard;
import '../domain/draft.dart' show linesOf;
import '../domain/invoice.dart';
import '../domain/sheet.dart';
import 'invoicing_providers.dart';
import 'parts.dart';

/// The words of an invoice in its own [language], whatever language the app is in.
AppStrings wordsOf(WidgetRef ref, InvoiceLanguage language) =>
    AppStrings(Locale(language.name), ref.read(featuresProvider).strings);

/// Shows the invoice as the client gets it, on a page of its own.
Future<void> showInvoiceSheet(BuildContext context, SheetData sheet) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (context) => OwnerGuard(
      child: AppPage(
        title: context.t('invoices.sheet.label'),
        actions: const [EyeAction()],
        children: [InvoiceSheet(sheet)],
      ),
    ),
  ),
);

/// The logo of the workspace, or the first letter of [name] while there is none.
class InvoiceLogo extends ConsumerWidget {
  const InvoiceLogo({super.key, required this.name, this.size = 44});

  final String name;
  final double size;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final logo = ref.watch(invoiceSettingsProvider).value?.value.logo;
    final image = logo == null ? null : ref.watch(attachmentImageProvider((id: logo.id, side: thumbnailSide))).value;
    final trimmed = name.trim();
    return ExcludeSemantics(
      child: Container(
        width: size,
        height: size,
        alignment: Alignment.center,
        clipBehavior: Clip.antiAlias,
        decoration: BoxDecoration(
          color: image == null ? AppColors.ink : AppColors.ground,
          borderRadius: BorderRadius.circular(AppRadius.nav),
        ),
        child: image == null
            ? Text(
                trimmed.isEmpty ? '?' : trimmed.characters.first.toUpperCase(),
                textScaler: TextScaler.noScaling,
                style: AppText.sectionTitle.copyWith(color: AppColors.onPrimary, fontSize: size * 0.42, height: 1.2),
              )
            : RawImage(image: image, width: size, height: size, fit: BoxFit.contain),
      ),
    );
  }
}

/// The invoice as the client gets it, in its own language and direction: what the PDF has on it, in the same order
/// (packages/contracts/openapi/invoicing.yaml). It is made of what is typed too, so parts can still be missing.
class InvoiceSheet extends ConsumerWidget {
  const InvoiceSheet(this.sheet, {super.key});

  final SheetData sheet;

  static final _plain = AppText.caption.copyWith(color: AppColors.ink);
  static final _strong = _plain.copyWith(fontWeight: FontWeight.w600);
  static final _label = AppText.caption.copyWith(fontWeight: FontWeight.w600);
  static final _number = _plain.copyWith(fontFeatures: AppText.rowAmount.fontFeatures);

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = wordsOf(ref, sheet.language);
    final app = ref.watch(moneyFormatterProvider);
    final formatter = MoneyFormatter(languageCode: sheet.language.name, hidden: app.hidden, exponents: app.exponents);
    return Semantics(
      container: true,
      label: context.t('invoices.sheet.label'),
      child: Directionality(
        textDirection: sheet.language == InvoiceLanguage.ar ? TextDirection.rtl : TextDirection.ltr,
        child: Container(
          key: const Key('invoice-sheet'),
          padding: const EdgeInsetsDirectional.all(AppSpacing.lg),
          decoration: BoxDecoration(
            color: AppColors.ground,
            border: Border.all(color: AppColors.line),
            borderRadius: BorderRadius.circular(AppRadius.field),
          ),
          child: LayoutBuilder(
            builder: (context, constraints) {
              final roomy = constraints.maxWidth / MediaQuery.textScalerOf(context).scale(1) >= 270;
              return Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  _head(words),
                  const SizedBox(height: AppSpacing.xl),
                  _about(words, roomy: roomy),
                  const SizedBox(height: AppSpacing.xl),
                  if (roomy) ..._table(words, formatter) else ..._stack(words, formatter),
                  const SizedBox(height: AppSpacing.lg),
                  _sums(words, formatter),
                  ..._ends(words),
                ],
              );
            },
          ),
        ),
      ),
    );
  }

  Widget _head(AppStrings words) {
    final stamp = switch (sheet.status) {
      InvoiceStatus.cancelled => words.t('invoices.sheet.cancelled'),
      InvoiceStatus.draft when sheet.number == null => words.t('invoices.sheet.draft'),
      _ => null,
    };
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        InvoiceLogo(name: sheet.from.name),
        const SizedBox(width: AppSpacing.md),
        Expanded(
          flex: 3,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(sheet.from.name, style: AppText.body.copyWith(fontWeight: FontWeight.w700)),
              for (final line in [...linesOf(sheet.from.tagline), ...linesOf(sheet.from.address)])
                // A phone number has a direction of its own.
                Text(isolate(line), style: AppText.caption),
            ],
          ),
        ),
        const SizedBox(width: AppSpacing.md),
        Expanded(
          flex: 2,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.end,
            children: [
              FittedBox(
                fit: BoxFit.scaleDown,
                child: Text(words.t('invoices.sheet.title'), style: AppText.workspaceName, maxLines: 1),
              ),
              if (sheet.number case final number?) Text(isolate(number), style: _label, textAlign: TextAlign.end),
              if (stamp != null) StatusText(stamp),
            ],
          ),
        ),
      ],
    );
  }

  Widget _about(AppStrings words, {required bool roomy}) {
    final to = sheet.to;
    final client = Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(words.t('invoices.sheet.to'), style: _label),
        if (to != null) ...[
          Text(to.name, style: AppText.body.copyWith(fontWeight: FontWeight.w700)),
          for (final line in [?to.email, ?to.phone]) Text('\u2066$line\u2069', style: AppText.caption),
        ],
      ],
    );
    Widget day(String label, String? day) => day == null
        ? const SizedBox.shrink()
        : Padding(
            padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.xs),
            child: Column(
              crossAxisAlignment: roomy ? CrossAxisAlignment.end : CrossAxisAlignment.start,
              children: [
                Text(label, style: AppText.caption),
                Text(words.longDay(day), style: _strong),
              ],
            ),
          );
    final days = Column(
      crossAxisAlignment: roomy ? CrossAxisAlignment.end : CrossAxisAlignment.start,
      children: [
        day(words.t('invoices.sheet.date'), sheet.issuedOn),
        day(words.t('invoices.sheet.pay_by'), sheet.dueOn),
      ],
    );
    return roomy
        ? Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(child: client),
              const SizedBox(width: AppSpacing.md),
              days,
            ],
          )
        : Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              client,
              const SizedBox(height: AppSpacing.md),
              days,
            ],
          );
  }

  String _figure(MoneyFormatter formatter, int? amount) =>
      amount == null ? '' : '\u2066${formatter.parts(Money(amount, sheet.currency)).number}\u2069';

  Widget _description(SheetLine line) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      for (final (at, text) in linesOf(line.description).indexed)
        Text(isolate(text), style: at == 0 ? _strong : AppText.caption),
    ],
  );

  List<Widget> _table(AppStrings words, MoneyFormatter formatter) {
    Widget cell(Widget child, {bool first = false}) => Padding(
      padding: EdgeInsetsDirectional.only(top: AppSpacing.sm, bottom: AppSpacing.sm, start: first ? 0 : AppSpacing.sm),
      child: child,
    );
    Widget end(String text, TextStyle style) => cell(Text(text, style: style, textAlign: TextAlign.end));
    return [
      Table(
        columnWidths: const {
          0: FlexColumnWidth(),
          1: IntrinsicColumnWidth(),
          2: IntrinsicColumnWidth(),
          3: IntrinsicColumnWidth(),
        },
        children: [
          TableRow(
            decoration: const BoxDecoration(
              border: Border(bottom: BorderSide(color: AppColors.ink, width: 1.5)),
            ),
            children: [
              cell(Text(words.t('invoices.sheet.for'), style: _label), first: true),
              end(words.t('invoices.sheet.quantity'), _label),
              end(words.t('invoices.sheet.price'), _label),
              end(words.t('invoices.sheet.total'), _label),
            ],
          ),
          for (final line in sheet.lines)
            TableRow(
              decoration: const BoxDecoration(
                border: Border(bottom: BorderSide(color: AppColors.line)),
              ),
              children: [
                cell(_description(line), first: true),
                end('\u2066${line.quantity}\u2069', _number),
                end(_figure(formatter, line.unit), _number),
                end(_figure(formatter, line.amount), _number.copyWith(fontWeight: FontWeight.w600)),
              ],
            ),
        ],
      ),
    ];
  }

  /// Where there is no room for four columns: the figures of a line stand under its words.
  List<Widget> _stack(AppStrings words, MoneyFormatter formatter) => [
    const Divider(color: AppColors.ink, height: 1.5, thickness: 1.5),
    for (final line in sheet.lines)
      Container(
        padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.sm),
        decoration: const BoxDecoration(
          border: Border(bottom: BorderSide(color: AppColors.line)),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            _description(line),
            Text(
              '\u2066${line.quantity} × ${line.unit == null ? '' : formatter.parts(Money(line.unit!, sheet.currency)).number}\u2069',
              style: AppText.caption,
              textAlign: TextAlign.start,
            ),
            Text(
              _figure(formatter, line.amount),
              style: _number.copyWith(fontWeight: FontWeight.w600),
              textAlign: TextAlign.end,
            ),
          ],
        ),
      ),
  ];

  Widget _sums(AppStrings words, MoneyFormatter formatter) {
    Widget step(String label, int amount) => Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.xs, start: AppSpacing.lg, end: AppSpacing.lg),
      child: Row(
        children: [
          Expanded(child: Text(label, style: AppText.caption)),
          Expanded(
            child: Text(
              _figure(formatter, amount),
              style: _number.copyWith(fontWeight: FontWeight.w600),
              textAlign: TextAlign.end,
            ),
          ),
        ],
      ),
    );
    final toPay = formatter.parts(sheet.toPay);
    final currency = Text(toPay.currency, style: AppText.caption);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (sheet.discount != 0) ...[
          step(words.t('invoices.sheet.subtotal'), sheet.subtotal),
          step(words.t('invoices.sheet.discount'), -sheet.discount),
        ],
        if (sheet.paid != 0) ...[
          step(words.t('invoices.sheet.total'), sheet.total),
          step(words.t('invoices.sheet.paid'), -sheet.paid),
        ],
        if (sheet.discount != 0 || sheet.paid != 0) const SizedBox(height: AppSpacing.sm),
        MergeSemantics(
          child: Container(
            key: const Key('invoice-sheet-total'),
            padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.lg, vertical: AppSpacing.md),
            decoration: BoxDecoration(color: AppColors.surface, borderRadius: BorderRadius.circular(AppRadius.field)),
            child: Wrap(
              alignment: WrapAlignment.spaceBetween,
              crossAxisAlignment: WrapCrossAlignment.center,
              spacing: AppSpacing.md,
              children: [
                Text(words.t('invoices.sheet.to_pay'), style: _strong),
                FittedBox(
                  fit: BoxFit.scaleDown,
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.baseline,
                    textBaseline: TextBaseline.alphabetic,
                    spacing: 6,
                    children: [
                      if (toPay.currencyFirst) currency,
                      Text('\u2066${toPay.number}\u2069', style: AppText.statFigure),
                      if (!toPay.currencyFirst) currency,
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }

  List<Widget> _ends(AppStrings words) => [
    for (final (key, text) in [
      ('invoices.sheet.how_to_pay', sheet.from.paymentDetails),
      ('invoices.sheet.notes', sheet.notes),
    ])
      if (linesOf(text) case final lines when lines.isNotEmpty) ...[
        const SizedBox(height: AppSpacing.lg),
        Text(words.t(key), style: _label),
        for (final line in lines) Text(isolate(line), style: _plain),
      ],
  ];
}
