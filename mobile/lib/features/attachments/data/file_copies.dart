import 'dart:async';
import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:path_provider/path_provider.dart';

import '../../../core/api/api_failure.dart';
import 'file_names.dart';

/// The copies of files the app holds for a short time, all under `attachments/` in its cache folder:
///
/// - `picked/`: what somebody chose and has not sent yet. Deleted when it was sent, removed or left behind.
/// - `opened/`: what another app of the phone reads. Nobody says when that app is done, so a file is deleted
///   [keepOpened] later, and at once when the user or the workspace changes.
///
/// What an earlier run of the app left there, or the packages that pick files left in their own places, is deleted
/// before the first use.
class FileCopies {
  FileCopies({
    this._cacheFolder = getTemporaryDirectory,
    Directory? packagesFolder,
    this._now = DateTime.now,
    this.keepOpened = const Duration(hours: 1),
  }) : _packagesFolder = packagesFolder ?? Directory.systemTemp;

  final Future<Directory> Function() _cacheFolder;

  /// Where the packages put their copies on an iPhone. On Android that is the cache folder.
  final Directory _packagesFolder;
  final DateTime Function() _now;
  final Duration keepOpened;

  final _timers = <Timer>{};

  /// Counts the times everything opened was deleted.
  int _generation = 0;

  Future<void>? _ready;

  /// Completes when the leftovers of an earlier run are gone. Never throws.
  Future<void> ready() => _ready ??= _quietly(() async {
    await _delete(await _folder('picked'));
    await _deleteOldOpened();
    await deletePackageCopies();
  });

  Future<Directory> _folder(String name) async => Directory('${(await _cacheFolder()).path}/attachments/$name');

  /// A new place for a picked file. Its name says nothing about the file.
  Future<File> newPicked() async {
    await ready();
    return File('${(await _ownFolder('picked')).path}/file');
  }

  /// Writes [bytes] for another app, in a folder of its own, and returns the file. [name] only decides what it is called
  /// there: see [safeFileName].
  Future<File> writeOpened(Uint8List bytes, {required String name, required String mime}) async {
    final generation = _generation;
    await ready();
    await _quietly(_deleteOldOpened);
    final folder = await _ownFolder('opened');
    final file = await File('${folder.path}/${safeFileName(name, mime)}').writeAsBytes(bytes, flush: true);
    if (generation != _generation) {
      // Somebody signed out or changed the workspace while it was being written.
      await delete(file);
      throw const FileFailure();
    }
    late final Timer timer;
    timer = Timer(keepOpened, () {
      _timers.remove(timer);
      unawaited(delete(file));
    });
    _timers.add(timer);
    return file;
  }

  Future<Directory> _ownFolder(String name) async =>
      (await (await _folder(name)).create(recursive: true)).createTemp('f');

  /// Deletes a file made by [newPicked] or [writeOpened] with its folder.
  Future<void> delete(File file) => _delete(file.parent);

  /// Deletes everything other apps were given.
  Future<void> deleteOpened() async {
    _generation++;
    _stopTimers();
    await _quietly(() async => _delete(await _folder('opened')));
  }

  Future<void> _deleteOldOpened() async {
    final now = _now();
    for (final folder in await _list(await _folder('opened'))) {
      final age = now.difference((await folder.stat()).modified);
      // Below zero: the phone's clock was set back, and nobody knows how old it is.
      if (age.isNegative || age >= keepOpened) await _delete(folder);
    }
  }

  /// Deletes the copies the packages made and do not clean up: the full-size photo beside the smaller one, and all of
  /// them after a crash. Only while nobody is picking: what was picked is taken out before.
  Future<void> deletePackageCopies() => _quietly(() async {
    for (final folder in {(await _cacheFolder()).path, _packagesFolder.path}) {
      for (final entry in await _list(Directory(folder))) {
        final name = entry.path.split('/').last;
        final ours = entry is Directory ? _packageFolder.hasMatch(name) : _packageFile.hasMatch(name);
        if (ours) await _delete(entry);
      }
    }
  });

  static const _uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

  /// Android: `<uuid>/<name>` of image_picker and file_selector. iPhone: `<bundle id>-Inbox/<name>` of the file browser.
  static final _packageFolder = RegExp('^$_uuid\$|.-Inbox\$');

  /// image_picker. Android: `scaled_<name>` and the camera's `<uuid><number>.jpg`. iPhone: `image_picker_<id>.jpg`.
  static final _packageFile = RegExp('^scaled_|^image_picker_|^$_uuid-?[0-9]+\\.jpg\$');

  void dispose() => _stopTimers();

  void _stopTimers() {
    for (final timer in _timers) {
      timer.cancel();
    }
    _timers.clear();
  }

  static Future<List<FileSystemEntity>> _list(Directory folder) async {
    try {
      return await folder.list(followLinks: false).toList();
    } on FileSystemException {
      // Not there, or not ours to read.
      return const [];
    }
  }

  static Future<void> _delete(FileSystemEntity entry) async {
    try {
      await entry.delete(recursive: true);
    } on FileSystemException {
      // Gone already. Whatever else it was, the next clean-up tries again.
    }
  }

  static Future<void> _quietly(Future<void> Function() job) async {
    try {
      await job();
    } on Object catch (error) {
      // No cache folder: nothing can lie in it. Adding and opening files say so themselves.
      debugPrint('attachments: clean-up failed: ${error.runtimeType}');
    }
  }
}
