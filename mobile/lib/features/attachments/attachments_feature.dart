import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';

export 'domain/attachment.dart' show Attachment, AttachmentKind, FileLook;
export 'domain/phone_files.dart';
export 'presentation/add_files.dart' show AttachmentFilesField;
export 'presentation/attachments_providers.dart'
    show attachmentChangesProvider, attachmentOpenerProvider, attachmentSourceProvider;
export 'presentation/attachments_section.dart';

/// Attachments (WP-105): files on the records of other features. It has no screen and no entry of its own. A record's
/// screen shows [AttachmentsSection]; the form of a new record collects files with [AttachmentFilesField] and sends them
/// with [uploadChosenFiles] once the record has an id.
///
/// `attachmentSourceProvider` and `attachmentOpenerProvider` wait for the package that picks and opens files. Until
/// then nothing offers to add a file, and only pictures open.
const attachmentsFeature = Feature(key: 'attachments', strings: {'ar': attachmentsAr, 'en': attachmentsEn});
