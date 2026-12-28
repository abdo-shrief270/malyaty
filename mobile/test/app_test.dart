import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/locale_controller.dart';

import 'support/harness.dart';

void main() {
  TextDirection direction(WidgetTester tester) => Directionality.of(tester.element(find.byKey(const Key('app-name'))));

  testWidgets('Arabic is the default and reads right to left', (tester) async {
    // A phone set to a language the app does not have.
    tester.platformDispatcher.localesTestValue = const [Locale('fr')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    await Harness(signedIn: false, language: null).pump(tester);

    expect(find.text('ماليّاتي'), findsOneWidget);
    expect(direction(tester), TextDirection.rtl);
  });

  testWidgets('English reads left to right and is remembered', (tester) async {
    final harness = Harness(signedIn: false);
    await harness.pump(tester);
    harness.container.read(localeProvider.notifier).set(const Locale('en'));
    await tester.pumpAndSettle();

    expect(find.text('Malyaty'), findsOneWidget);
    expect(direction(tester), TextDirection.ltr);
    expect(harness.prefs.values['app.locale'], 'en');
  });

  testWidgets('the language switch on the sign-in screen works', (tester) async {
    await Harness(signedIn: false, language: 'ar').pump(tester);
    await tapVisible(tester, find.byKey(const Key('language-switch')));
    expect(direction(tester), TextDirection.ltr);
  });
}
