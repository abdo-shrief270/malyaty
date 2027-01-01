import '../../../core/api/json.dart';
import '../../../core/text/digits.dart';
import '../../attachments/attachments_feature.dart' show Attachment;
import 'invoice.dart';

/// What is on every invoice, and what a new one starts with (`InvoiceSettings` in
/// packages/contracts/openapi/invoicing.yaml).
class InvoiceSettings {
  InvoiceSettings.fromJson(Json json)
    : businessName = asStringOrNull(json['business_name']),
      tagline = asStringOrNull(json['tagline']),
      address = asStringOrNull(json['address']),
      paymentDetails = asStringOrNull(json['payment_details']),
      defaultNotes = asStringOrNull(json['default_notes']),
      defaultLanguage = InvoiceLanguage.parse(json['default_language']),
      dueDays = asInt(json['due_days']),
      nextNumberText = asString(json['next_number_text']),
      // Read without the signed link that opens it.
      logo = json['logo'] is Json ? Attachment.fromJson(asJson(json['logo'])) : null,
      canUpdate = asBool(asJson(json['can'])['update']);

  /// Null for the name of the workspace.
  final String? businessName;
  final String? tagline;
  final String? address;
  final String? paymentDetails;
  final String? defaultNotes;
  final InvoiceLanguage defaultLanguage;

  /// How long a client has to pay.
  final int dueDays;

  /// `INV-0013`
  final String nextNumberText;
  final Attachment? logo;
  final bool canUpdate;
}

/// The three parts the API keeps `INV-0013` in. They are sent together.
typedef NextNumber = ({String prefix, int number, int digits});

/// Null when [text] does not end with a number the API takes.
NextNumber? readNextNumber(String text) {
  final match = RegExp(r'^(.*?)(\d{1,9})$').firstMatch(westernDigits(text).trim());
  if (match == null) return null;
  final (prefix, digits) = (match[1]!, match[2]!);
  if (prefix.length > 20 || int.parse(digits) < 1) return null;
  return (prefix: prefix, number: int.parse(digits), digits: digits.length);
}

/// How many days a client has to pay, as it is typed: 0 to 365. Null when it is none.
int? readDays(String text) {
  final days = int.tryParse(westernDigits(text).trim());
  return days == null || days < 0 || days > 365 ? null : days;
}
