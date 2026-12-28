/// The English strings of attachments. `strings_ar.dart` holds the same keys; a test checks it.
const Map<String, String> attachmentsEn = {
  // The files of a record
  'attachments.title': 'Attachments',
  'attachments.empty': 'No files yet.',
  'attachments.images_only': 'The app shows only pictures for now. Open other files on the web.',
  'attachments.no_app': 'No app on your phone opens this file.',
  'attachments.ends_on': 'Ends on {date}',
  'attachments.ended_on': 'Ended on {date}',
  'attachments.size_kb': '{count} KB',
  'attachments.size_mb': '{count} MB',
  'attachments.look.pdf': 'PDF',
  'attachments.look.word': 'Word',
  'attachments.look.excel': 'Excel',
  'attachments.look.csv': 'CSV',
  'attachments.look.text': 'Text',
  'attachments.look.other': 'File',

  // Adding
  'attachments.add': 'Add files',
  'attachments.kind': 'What is it?',
  'attachments.kind.receipt': 'Receipt',
  'attachments.kind.invoice': 'Invoice',
  'attachments.kind.contract': 'Contract',
  'attachments.kind.warranty': 'Warranty',
  'attachments.kind.statement': 'Account statement',
  'attachments.kind.other': 'Something else',
  'attachments.ends': 'End date',
  'attachments.ends_none': 'Not set',
  'attachments.ends_clear': 'Clear the end date',
  'attachments.ends_help':
      'Optional. If you set it, the app reminds you two weeks before, or the next day if it is closer than that.',
  'attachments.from.camera': 'Camera',
  'attachments.from.gallery': 'Photos',
  'attachments.from.files': 'Files',
  'attachments.accepted': 'Pictures, PDF, Word, Excel, CSV or text, up to {max} MB each.',
  'attachments.preparing': 'Getting your files ready. This can take a moment.',
  'attachments.after_saving': 'Files are added after you save.',
  'attachments.adding': 'Adding files',
  'attachments.saved_adding': 'Saved. Only your files are left to add.',
  'attachments.left_workspace': 'You moved to another workspace. Files that had not arrived are not added. Open the record in its own workspace to add them.',
  'attachments.go_on': 'Continue',

  // On its way
  'attachments.waiting': 'Waiting',
  'attachments.sending': 'Uploading',
  'attachments.checking': 'The connection was lost. We are checking whether the file arrived.',
  'attachments.unsure': 'The connection was lost and the file may have arrived. The list is up to date: if the file is in it, do not upload it again.',
  'attachments.unchecked':
      'The connection was lost and the file may have arrived. We could not load the list to check.',
  'attachments.load_list': 'Load the list',
  'attachments.send_again': 'Upload again',
  'attachments.remove': 'Remove from here',
  'attachments.leave_title': 'Your files are still uploading',
  'attachments.leave_confirm': 'If you leave now, files that have not finished uploading may not be added.',
  'attachments.leave': 'Leave',
  'attachments.stay': 'Wait',

  // Deleting
  'attachments.delete': 'Delete file',
  'attachments.delete_named': 'Delete {name}',
  'attachments.delete_title': 'Delete {name}?',
  'attachments.delete_confirm': 'The file is deleted for good, for everyone who sees it.',
  'attachments.deleted': 'The file is deleted.',

  // What went wrong
  'attachments.error.empty': 'This file is empty.',
  'attachments.error.too_large': 'This file is too large. The largest size is {max} MB.',
  'attachments.error.type': 'This type cannot be added. Use a picture, PDF, Word, Excel, CSV or text file.',
  'attachments.error.storage_full': 'The storage of your plan is full. Delete files you do not need, then try again.',
  'attachments.error.too_many': 'You uploaded many files in a short time. Wait a minute, then try again.',
  'attachments.error.too_many_seconds':
      'You uploaded many files in a short time. Wait, then try again. Seconds left: {seconds}.',
  'attachments.error.not_stored': 'We could not save the file, and nothing was added. Try again.',
  'attachments.error.not_allowed':
      'Your phone does not let the app use the camera or your photos. Allow it in the phone settings.',
  'attachments.error.no_pick': 'The file could not be picked. Try again.',
  'attachments.error.unreadable': 'Your phone cannot show this picture. Open it on the web.',

  // The activity log
  'activity.action.attachment.added': 'Added a file',
  'activity.action.attachment.deleted': 'Deleted a file',
  'activity.action.attachment.expiry_reminded': 'Reminder: a file ends soon',
};
