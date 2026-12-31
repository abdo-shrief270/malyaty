import 'package:flutter/foundation.dart';

import '../../../core/api/api_failure.dart';
import '../domain/attachment.dart';
import '../domain/phone_files.dart';

enum UploadStatus {
  /// Its turn has not come.
  waiting,
  sending,

  /// It was not taken: [UploadItem.error] says why, or [UploadItem.problem] when it was not even sent.
  refused,

  /// The answer never came, and the record's list is being loaded to look for it.
  checking,

  /// The answer never came. The list on the screen is fresh: the person looks there and decides.
  unsure,

  /// The answer never came, and the list did not load either. Sending again now could add the file twice.
  unchecked,
}

/// One file on its way to a record.
class UploadItem {
  UploadItem._(this.file) : problem = file.problem {
    status = problem == null ? UploadStatus.waiting : UploadStatus.refused;
  }

  final ChosenFile file;
  final FileProblem? problem;
  late UploadStatus status;
  Object? error;

  /// Sending the same file again can help: not when the file itself is the trouble.
  bool get canRetry =>
      status == UploadStatus.unsure || (status == UploadStatus.refused && problem == null && !_isAboutTheFile(error));
}

/// The API looked at this file and refused it. The next one may pass.
bool _isAboutTheFile(Object? error) =>
    (error is ValidationFailure && error.fields.containsKey('file')) || (error is ServerFailure && error.status == 413);

/// Whether the file can be on the record although the answer says nothing about it. The upload has no idempotency key, so
/// this is asked before anything is sent again.
bool _mayHaveArrived(ApiFailure failure) =>
    failure is NetworkFailure ||
    (failure is ServerFailure && (failure.status ?? 500) >= 500 && failure.code != 'service_unavailable');

/// Sends files to one record, one after the other, and keeps those that did not arrive with the reason. It lives as long
/// as the widget that shows it: nothing is sent behind the person's back. The phone's copy of a file is deleted when it
/// arrived, when it is removed, and with the queue; one that was not taken keeps its copy for another try.
class UploadQueue extends ChangeNotifier {
  UploadQueue({required this.send, required this.onArrived, required this.reload, required this.isCurrent});

  final Future<Attachment> Function(ChosenFile file) send;
  final void Function(Attachment attachment) onArrived;

  /// Loads the record's list again. True when a fresh one is on the screen.
  final Future<bool> Function() reload;

  /// False once the user or the workspace is another one: a file must never go there.
  final bool Function() isCurrent;

  final _items = <UploadItem>[];
  bool _running = false;
  bool _disposed = false;

  List<UploadItem> get items => List.unmodifiable(_items);

  /// Files would be lost by leaving now.
  bool get isSending => _items.any((i) => i.status == UploadStatus.waiting || i.status == UploadStatus.sending);

  void add(List<ChosenFile> files) {
    for (final item in files.map(UploadItem._)) {
      _items.add(item);
      if (item.problem != null) item.file.file.discard();
    }
    _start();
  }

  void retry(UploadItem item) {
    if (!item.canRetry) return;
    item
      ..status = UploadStatus.waiting
      ..error = null;
    _start();
  }

  /// Takes it off the screen. Nothing happens on the record.
  void remove(UploadItem item) {
    _items.remove(item);
    item.file.file.discard();
    notifyListeners();
  }

  void _clear() {
    _items.map((item) => item.file).discard();
    _items.clear();
  }

  /// Loads the list again for a file nobody knows about.
  Future<void> check(UploadItem item) async {
    item.status = UploadStatus.checking;
    notifyListeners();
    await _look();
  }

  void _start() {
    notifyListeners();
    if (!_running) _run();
  }

  Future<void> _run() async {
    _running = true;
    var arrived = false;
    while (!_disposed) {
      final item = _items.where((i) => i.status == UploadStatus.waiting).firstOrNull;
      if (item == null) break;
      if (!isCurrent()) {
        _clear();
        break;
      }
      item.status = UploadStatus.sending;
      notifyListeners();
      try {
        final attachment = await item.file.file.use(() => send(item.file));
        if (_disposed) return;
        arrived = true;
        _items.remove(item);
        item.file.file.discard();
        onArrived(attachment);
      } on ApiFailure catch (failure) {
        if (_disposed) return;
        item
          ..error = failure
          ..status = _mayHaveArrived(failure) ? UploadStatus.checking : UploadStatus.refused;
        // No connection, no room, no right: the rest would meet the same, and was not sent.
        if (failure is! FileFailure && !_isAboutTheFile(failure)) {
          for (final next in _items.where((i) => i.status == UploadStatus.waiting)) {
            next
              ..error = failure
              ..status = UploadStatus.refused;
          }
        }
      }
      notifyListeners();
    }
    _running = false;
    if (_disposed) return;
    if (arrived || _items.any((i) => i.status == UploadStatus.checking)) await _look();
  }

  Future<void> _look() async {
    bool fresh;
    try {
      fresh = await reload();
    } on Object {
      fresh = false;
    }
    if (_disposed) return;
    for (final item in _items.where((i) => i.status == UploadStatus.checking)) {
      item.status = fresh ? UploadStatus.unsure : UploadStatus.unchecked;
    }
    notifyListeners();
  }

  @override
  void dispose() {
    _disposed = true;
    _clear();
    super.dispose();
  }
}
