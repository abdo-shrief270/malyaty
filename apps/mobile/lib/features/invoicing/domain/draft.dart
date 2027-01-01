import 'dart:convert';

import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../currency/currency_feature.dart' show isoDay;
import '../../transactions/transactions_feature.dart' show Named;
import 'amounts.dart';
import 'invoice.dart';
import 'settings.dart';

const maxInvoiceLines = 100;

/// The most time entries on one invoice, on all its lines together.
const maxInvoiceTime = 1000;

/// The longest texts the API takes.
const maxLineDescription = 500;
const maxInvoiceNotes = 1000;

/// [day] (`YYYY-MM-DD`) and so many days more.
String daysAfter(String day, int days) {
  final date = DateTime.parse(day);
  return isoDay(DateTime.utc(date.year, date.month, date.day + days));
}

/// How many days [to] is after [from]: negative when it is before.
int daysBetween(String from, String to) {
  DateTime utc(String day) {
    final date = DateTime.parse(day);
    return DateTime.utc(date.year, date.month, date.day);
  }

  return utc(to).difference(utc(from)).inDays;
}

/// Lines without the ends of lines that nobody sees.
String tidyLines(String text) => linesOf(text).join('\n');

List<String> linesOf(String? text) =>
    [for (final line in (text ?? '').split(RegExp(r'\r\n?|\n'))) line.trim()].where((line) => line.isNotEmpty).toList();

/// One line of an invoice as somebody fills it in.
class DraftLine {
  const DraftLine({
    this.description = '',
    this.quantity = '1',
    this.price,
    this.milestoneId,
    this.timeEntryIds = const [],
  });

  DraftLine.of(InvoiceItem item)
    : description = item.description,
      quantity = item.quantity,
      price = item.unitAmount.amount,
      milestoneId = item.milestoneId,
      timeEntryIds = item.timeEntryIds;

  /// This one with another [price].
  DraftLine withPrice(int? price) => DraftLine(
    description: description,
    quantity: quantity,
    price: price,
    milestoneId: milestoneId,
    timeEntryIds: timeEntryIds,
  );

  final String description;

  /// As the API writes it. Of time it is what the API makes of the hours.
  final String quantity;

  /// Of one, in minor units. Null for a stage or for hours whose price nobody gave yet.
  final int? price;

  /// The stage of the project it asks to be paid for.
  final String? milestoneId;

  /// The work it asks to be paid for.
  final List<String> timeEntryIds;

  bool get isTime => timeEntryIds.isNotEmpty;

  /// It belongs to a project, and goes with it.
  bool get isWork => milestoneId != null || isTime;

  /// Null while its price is missing, or when it is more than an amount can be.
  int? get amount {
    final hundredths = readQuantity(quantity);
    return hundredths == null || price == null ? null : lineAmount(hundredths, price!);
  }

  /// The API would take it.
  bool get isComplete {
    final lines = linesOf(description).length;
    return lines >= 1 && lines <= 2 && amount != null;
  }

  Json toJson(String currency) => {
    'description': tidyLines(description),
    if (isTime) 'time_entry_ids': timeEntryIds else 'quantity': quantityText(readQuantity(quantity)!),
    'unit_amount': Money(price!, currency).toJson(),
    'milestone_id': ?milestoneId,
  };

  /// What somebody can change of it, to tell whether they did.
  List<Object?> get content => [description, quantity, price, milestoneId, ...timeEntryIds];
}

/// An invoice as somebody fills it in. Days nobody chose are null: a draft that is sent next week is dated next week.
class InvoiceDraft {
  InvoiceDraft({
    this.contact,
    this.project,
    this.issuedOn,
    this.dueOn,
    required this.language,
    required this.currency,
    List<DraftLine>? lines,
    this.discount = 0,
    this.notes = '',
  }) : lines = lines ?? [];

  /// A new one, with what the settings say.
  InvoiceDraft.start(InvoiceSettings settings, {required this.currency})
    : language = settings.defaultLanguage,
      notes = settings.defaultNotes ?? '',
      discount = 0,
      lines = [];

  InvoiceDraft.of(FullInvoice invoice)
    : contact = invoice.contact,
      project = invoice.project,
      issuedOn = invoice.issuedOn,
      dueOn = invoice.dueOn,
      language = invoice.language,
      currency = invoice.currency,
      lines = [for (final item in invoice.items) DraftLine.of(item)],
      discount = invoice.discount.amount,
      notes = invoice.notes ?? '';

  Named? contact;
  Named? project;

  /// `YYYY-MM-DD`
  String? issuedOn;
  String? dueOn;
  InvoiceLanguage language;
  String currency;
  List<DraftLine> lines;

  /// In minor units.
  int discount;
  String notes;

  /// Null when it is more than an amount can be. A line whose price is missing counts as nothing.
  int? get subtotal => sumOfAmounts(lines.map((line) => line.amount ?? 0));

  int get total {
    final left = (subtotal ?? 0) - discount;
    return left < 0 ? 0 : left;
  }

  /// The same digits in another [currency], whose decimals go [from] the ones of this one [to] others. False when the
  /// discount has decimals the other one does not know: it is 0 then, and somebody has to write it again.
  bool moveTo(String currency, {required int from, required int to}) {
    final kept = withExponent(discount, from: from, to: to);
    this.currency = currency;
    discount = kept ?? 0;
    lines = [
      for (final line in lines)
        line.price == null ? line : line.withPrice(withExponent(line.price!, from: from, to: to)),
    ];
    return kept != null;
  }

  static String _contentOf(List<DraftLine> lines) => jsonEncode([for (final line in lines) line.content]);

  /// Takes over what is different in the newest version of the invoice: from [before], what the form was filled with, to
  /// [now]. What the person changed stays. Lines and a discount belong to a project and a currency, and follow only
  /// while these are the same.
  void follow(InvoiceDraft before, InvoiceDraft now) {
    if ((contact?.id, project?.id, currency) == (before.contact?.id, before.project?.id, before.currency)) {
      contact = now.contact;
      project = now.project;
      currency = now.currency;
    }
    if ((project?.id, currency) == (now.project?.id, now.currency)) {
      final mine = _contentOf(lines);
      if (mine == _contentOf(before.lines) && mine != _contentOf(now.lines)) lines = now.lines;
      if (discount == before.discount) discount = now.discount;
    }
    if (issuedOn == before.issuedOn) issuedOn = now.issuedOn;
    if (dueOn == before.dueOn) dueOn = now.dueOn;
    if (language == before.language) language = now.language;
    if (notes.trim() == before.notes.trim()) notes = now.notes;
  }

  /// How many time entries still fit.
  int get timeRoom => maxInvoiceTime - lines.fold(0, (sum, line) => sum + line.timeEntryIds.length);

  /// Everything somebody can type or choose, to tell whether they did.
  String get content => jsonEncode([
    contact?.id,
    project?.id,
    issuedOn,
    dueOn,
    language.name,
    currency,
    [for (final line in lines) line.content],
    discount,
    notes.trim(),
  ]);

  /// `InvoiceInput`. With a project the client and the currency are the project's, and left out.
  Json toJson() => {
    'project_id': project?.id,
    if (project == null) ...{'contact_id': contact?.id, 'currency': currency},
    'issued_on': issuedOn,
    'due_on': dueOn,
    'language': language.name,
    'notes': notes.trim().isEmpty ? null : notes.trim(),
    'discount': discount == 0 ? null : Money(discount, currency).toJson(),
    'items': [for (final line in lines) line.toJson(currency)],
  };

  /// Only what differs from [saved]. All that has a price goes along when what it belongs to is another: the currency can
  /// be another one too.
  Json changesFrom(FullInvoice saved) {
    final now = toJson();
    final before = InvoiceDraft.of(saved).toJson();
    final changes = {
      for (final MapEntry(:key, :value) in now.entries)
        if (!before.containsKey(key) || jsonEncode(before[key]) != jsonEncode(value)) key: value,
    };
    final moved = changes.containsKey('project_id') || changes.containsKey('currency');
    return moved ? {...changes, 'discount': now['discount'], 'items': now['items']} : changes;
  }
}
