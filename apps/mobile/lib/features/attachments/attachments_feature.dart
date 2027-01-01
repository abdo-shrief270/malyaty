import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/attachments_providers.dart';

export 'data/photo_bytes.dart';
export 'domain/attachment.dart' show Attachment, AttachmentKind, FileLook;
export 'domain/phone_files.dart';
export 'presentation/add_files.dart' show AttachmentFilesField;
export 'presentation/attachments_providers.dart'
    show
        attachmentChangesProvider,
        attachmentImageProvider,
        attachmentOpenerProvider,
        attachmentSourceProvider,
        fileCopiesProvider,
        fullImageSide,
        thumbnailSide;
export 'presentation/attachments_section.dart';

/// Attachments (WP-105): files on the records of other features. It has no screen and no entry of its own. A record's
/// screen shows [AttachmentsSection]; the form of a new record collects files with [AttachmentFilesField] and sends them
/// with [uploadChosenFiles] once the record has an id.
///
/// `attachmentSourceProvider` picks files with the phone's camera, photos and file browser, and
/// `attachmentOpenerProvider` opens a PDF or an office file in another app. Both keep their copies in `FileCopies`.
const attachmentsFeature = Feature(
  key: 'attachments',
  strings: {'ar': attachmentsAr, 'en': attachmentsEn},
  onStart: _cleanUp,
);

/// What an earlier run of the app gave to other apps does not wait until somebody opens a file again.
void _cleanUp(WidgetRef ref) {
  if (ref.read(onPhoneProvider)) ref.read(fileCopiesProvider);
}
