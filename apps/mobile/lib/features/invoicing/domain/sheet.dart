import '../../../core/money/money.dart';
import 'amounts.dart';
import 'draft.dart';
import 'invoice.dart';
import 'settings.dart';

/// A line as it is printed. Something of one that is being written can be missing.
typedef SheetLine = ({String description, String quantity, int? unit, int? amount});

/// What the client gets, of an invoice that is there or of one that is being written.
class SheetData {
  const SheetData({
    required this.language,
    required this.currency,
    required this.from,
    required this.lines,
    required this.subtotal,
    required this.discount,
    required this.total,
    this.status = InvoiceStatus.draft,
    this.number,
    this.issuedOn,
    this.dueOn,
    this.to,
    this.paid = 0,
    this.notes,
  });

  /// [invoice] as it stands. A draft shows the days it would get [today], and [settings] say which.
  factory SheetData.of(FullInvoice invoice, {required String today, InvoiceSettings? settings, String? number}) {
    final issuedOn = invoice.issuedOn ?? (invoice.isDraft ? today : null);
    return SheetData(
      language: invoice.language,
      currency: invoice.currency,
      status: invoice.status,
      number: invoice.number ?? number,
      issuedOn: issuedOn,
      dueOn: invoice.dueOn ?? _usualDue(invoice.isDraft ? issuedOn : null, settings),
      from: invoice.from,
      to: invoice.to,
      lines: [
        for (final item in invoice.items)
          (
            description: item.description,
            quantity: item.quantity,
            unit: item.unitAmount.amount,
            amount: item.amount.amount,
          ),
      ],
      subtotal: invoice.subtotal.amount,
      discount: invoice.discount.amount,
      total: invoice.total.amount,
      paid: invoice.paid.amount,
      notes: invoice.notes,
    );
  }

  /// [draft] while it is being written.
  factory SheetData.draft(
    InvoiceDraft draft, {
    required String today,
    required InvoiceSettings settings,
    required InvoiceSender from,
    InvoiceClient? to,
    String? number,
  }) => SheetData(
    language: draft.language,
    currency: draft.currency,
    number: number ?? settings.nextNumberText,
    issuedOn: draft.issuedOn ?? today,
    dueOn: draft.dueOn ?? _usualDue(draft.issuedOn ?? today, settings),
    from: from,
    to: to,
    lines: [
      for (final line in draft.lines)
        (
          description: line.description,
          quantity: switch (readQuantity(line.quantity)) {
            final hundredths? => quantityText(hundredths),
            null => '',
          },
          unit: line.price,
          amount: line.amount,
        ),
    ],
    subtotal: draft.subtotal ?? 0,
    discount: draft.discount,
    total: draft.total,
    notes: draft.notes,
  );

  /// One line for [client], to show what the settings make of an invoice.
  factory SheetData.example({
    required InvoiceLanguage language,
    required String currency,
    required String number,
    required String today,
    required int dueDays,
    required InvoiceSender from,
    required String client,
    required String description,
    required int amount,
    String? notes,
  }) => SheetData(
    language: language,
    currency: currency,
    number: number,
    issuedOn: today,
    dueOn: daysAfter(today, dueDays),
    from: from,
    to: InvoiceClient(name: client),
    lines: [(description: description, quantity: '1', unit: amount, amount: amount)],
    subtotal: amount,
    discount: 0,
    total: amount,
    notes: notes,
  );

  static String? _usualDue(String? issuedOn, InvoiceSettings? settings) =>
      issuedOn == null || settings == null ? null : daysAfter(issuedOn, settings.dueDays);

  final InvoiceLanguage language;
  final String currency;
  final InvoiceStatus status;
  final String? number;

  /// `YYYY-MM-DD`
  final String? issuedOn;
  final String? dueOn;
  final InvoiceSender from;
  final InvoiceClient? to;
  final List<SheetLine> lines;

  /// In minor units, as the rest.
  final int subtotal;
  final int discount;
  final int total;
  final int paid;
  final String? notes;

  Money get toPay => Money(total - paid, currency);
}

/// Who the invoices of a workspace are from, as [settings] and the [workspace]'s name say.
InvoiceSender senderOf(InvoiceSettings settings, String workspace) => InvoiceSender(
  name: settings.businessName ?? workspace,
  tagline: settings.tagline,
  address: settings.address,
  paymentDetails: settings.paymentDetails,
);
