import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:material_ui/material_ui.dart';

final _workspace = NotifierProvider<_Workspace, String>(_Workspace.new);

class _Workspace extends Notifier<String> {
  @override
  String build() => 'home';

  void set(String id) => state = id;
}

void main() {
  testWidgets('another workspace never shows the last one, a refresh keeps what is there', (tester) async {
    var answer = Completer<String>();
    final data = FutureProvider<String>((ref) {
      ref.watch(_workspace);
      return answer.future;
    });
    final container = ProviderContainer();
    addTearDown(container.dispose);
    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: container,
        child: Directionality(
          textDirection: TextDirection.rtl,
          child: Consumer(
            builder: (_, ref, _) => AsyncBody<String>(
              value: ref.watch(data),
              loading: const Text('loading'),
              builder: (_, value) => Text(value),
            ),
          ),
        ),
      ),
    );
    expect(find.text('loading'), findsOneWidget);
    answer.complete('from home');
    await tester.pumpAndSettle();
    expect(find.text('from home'), findsOneWidget);

    answer = Completer();
    container.invalidate(data);
    await tester.pump();
    expect(find.text('from home'), findsOneWidget);
    answer.complete('from home, again');
    await tester.pumpAndSettle();

    answer = Completer();
    container.read(_workspace.notifier).set('shop');
    await tester.pump();
    expect(find.text('loading'), findsOneWidget);
    expect(find.text('from home, again'), findsNothing);
    answer.complete('from shop');
    await tester.pumpAndSettle();
    expect(find.text('from shop'), findsOneWidget);
  });
}
