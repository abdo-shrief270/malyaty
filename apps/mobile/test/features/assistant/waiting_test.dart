import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/features/assistant/presentation/waiting.dart';

void main() {
  testWidgets('asks every second, later less often, and gives up in the end', (tester) async {
    var asked = 0;
    var lost = 0;
    final waiting = Waiting(ask: () async => ++asked == 0, onLost: () => lost++)..start();
    await tester.pump(const Duration(seconds: 15));
    expect(asked, 15);
    await tester.pump(const Duration(seconds: 10));
    expect(asked, 19);
    await tester.pump(const Duration(minutes: 5));
    expect((asked, lost, waiting.isOn), (60, 1, false));
  });

  testWidgets('one question at a time, and an old answer plans nothing', (tester) async {
    var asked = 0;
    final waiting = Waiting(
      ask: () async {
        asked++;
        await Future<void>.delayed(const Duration(seconds: 5));
        return false;
      },
      onLost: () {},
    )..start();
    await tester.pump(const Duration(seconds: 4));
    expect(asked, 1);
    waiting.stop();
    await tester.pump(const Duration(minutes: 1));
    expect(asked, 1);
    waiting
      ..start()
      ..isWatched = false;
    await tester.pump(const Duration(minutes: 1));
    expect(asked, 1);
    waiting.isWatched = true;
    await tester.pump(Duration.zero);
    expect(asked, 2);
    waiting.stop();
    await tester.pump(const Duration(seconds: 5));
  });

  testWidgets('a few failures in a row end it, one alone does not', (tester) async {
    var asked = 0;
    var lost = 0;
    Waiting(ask: () async => ++asked == 4 ? false : throw const NetworkFailure(), onLost: () => lost++).start();
    await tester.pump(const Duration(seconds: 7));
    expect((asked, lost), (7, 0));
    await tester.pump(const Duration(seconds: 60));
    expect((asked, lost), (8, 1));
  });
}
