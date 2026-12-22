import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/locale_controller.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  test('every string exists in Arabic and English', () {
    expect(AppStrings.values['ar']!.keys.toSet(), AppStrings.values['en']!.keys.toSet());
    expect(AppStrings.values['ar'], contains('app.name'));
  });

  testWidgets('Arabic is the default and reads right to left', (tester) async {
    // A phone set to a language the app does not have.
    tester.platformDispatcher.localesTestValue = const [Locale('fr')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    await tester.pumpWidget(const ProviderScope(child: App()));
    await tester.pumpAndSettle();

    expect(find.text('ماليّاتي'), findsOneWidget);
    expect(Directionality.of(tester.element(find.byKey(const Key('app-name')))), TextDirection.rtl);
  });

  testWidgets('English reads left to right', (tester) async {
    final container = ProviderContainer();
    addTearDown(container.dispose);
    container.read(localeProvider.notifier).set(const Locale('en'));

    await tester.pumpWidget(UncontrolledProviderScope(container: container, child: const App()));
    await tester.pumpAndSettle();

    expect(find.text('Malyaty'), findsOneWidget);
    expect(Directionality.of(tester.element(find.byKey(const Key('app-name')))), TextDirection.ltr);
  });
}
