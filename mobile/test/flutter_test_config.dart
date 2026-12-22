import 'dart:async';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

/// Runs before every test file. The app's real fonts are loaded once, so that "nothing overflows" says something about
/// the text people see.
Future<void> testExecutable(FutureOr<void> Function() testMain) async {
  setUpAll(() async {
    TestWidgetsFlutterBinding.ensureInitialized();
    final cairo = FontLoader('Cairo');
    for (final weight in ['Regular', 'Medium', 'SemiBold', 'Bold', 'ExtraBold']) {
      cairo.addFont(File('assets/fonts/Cairo-$weight.ttf').readAsBytes().then(ByteData.sublistView));
    }
    await cairo.load();
  });
  await testMain();
}
