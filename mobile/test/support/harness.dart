import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:malyaty/app/app.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/core/lock/pin_hasher.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/core/storage/storage_providers.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:material_ui/material_ui.dart';

import 'fakes.dart';
import 'fixtures.dart';

/// Everything around the app that a test replaces: storage, the API, biometrics, the clock.
class Harness {
  Harness({this.signedIn = true, Map<String, dynamic>? user, String? language, this.features = const []}) {
    if (signedIn) {
      secure.values[SessionController.tokenKey] = 'device-token';
    }
    if (language != null) prefs.values['app.locale'] = language;
    api
      ..json('GET /me', {'data': user ?? userJson()})
      ..json('GET /me/workspaces', {
        'data': [workspaceJson()],
      })
      ..json('GET /me/capabilities', capabilitiesJson())
      ..noContent('POST /auth/logout');
  }

  final bool signedIn;
  final List<Feature> features;
  final secure = FakeSecureStore();
  final prefs = FakeKeyValueStore();
  final api = FakeApi();
  final biometrics = FakeBiometrics(available: false);
  DateTime now = DateTime.utc(2026, 12, 22, 12);

  late final ProviderContainer container = ProviderContainer(
    retry: noRetry,
    overrides: [
      secureStoreProvider.overrideWithValue(secure),
      keyValueStoreProvider.overrideWithValue(prefs),
      httpClientProvider.overrideWithValue(api.client),
      deviceIdentityProvider.overrideWithValue(const FakeDeviceIdentity()),
      biometricAuthenticatorProvider.overrideWithValue(biometrics),
      pinHasherProvider.overrideWithValue(PinHasher(iterations: 2)),
      clockProvider.overrideWithValue(() => now),
      featuresProvider.overrideWithValue(FeatureIndex(features)),
    ],
  );

  /// Turns the app lock on, as if it had been set before this start of the app.
  void lockWith(String pin, {bool biometric = false, int timeoutSeconds = 60, int failedAttempts = 0}) {
    secure.values['lock.settings'] = lockJson(
      pin,
      biometric: biometric,
      timeoutSeconds: timeoutSeconds,
      failedAttempts: failedAttempts,
    );
  }

  /// Starts the app. [small] is a small phone (320 x 640) with text enlarged by half.
  Future<void> pump(WidgetTester tester, {bool small = false, Size size = const Size(390, 844)}) async {
    await loadAppFonts();
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = small ? const Size(320, 640) : size;
    if (small) tester.platformDispatcher.textScaleFactorTestValue = 1.5;
    addTearDown(tester.view.reset);
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
    addTearDown(container.dispose);
    await tester.pumpWidget(UncontrolledProviderScope(container: container, child: const App()));
    await tester.pumpAndSettle();
  }
}

String lockJson(String pin, {bool biometric = false, int timeoutSeconds = 60, int failedAttempts = 0}) {
  final hash = PinHasher(iterations: 2).hash(pin);
  return '{"pin":{"salt":"${hash.salt}","hash":"${hash.hash}","iterations":2},"biometric":$biometric,'
      '"timeout_seconds":$timeoutSeconds,"failed_attempts":$failedAttempts}';
}

/// The string for [key] in the given language, as the app would show it.
String text(String key, {String language = 'ar', Map<String, Object?> params = const {}}) =>
    AppStrings(Locale(language)).t(key, params);

/// Scrolls the screen in front until [finder] is there and in view. A list builds only the rows near the screen, so it
/// goes up first and then down step by step.
Future<void> scrollTo(WidgetTester tester, Finder finder) async {
  if (finder.evaluate().isEmpty) {
    final list = find.byType(ListView).hitTestable().last;
    await tester.fling(list, const Offset(0, 3000), 5000);
    await tester.pumpAndSettle();
    for (var i = 0; i < 40 && finder.evaluate().isEmpty; i++) {
      await tester.drag(list, const Offset(0, -200));
      await tester.pumpAndSettle();
    }
  }
  await tester.ensureVisible(finder);
  await tester.pumpAndSettle();
}

/// Scrolls [finder] into view and taps it.
Future<void> tapVisible(WidgetTester tester, Finder finder) async {
  await scrollTo(tester, finder);
  await tester.tap(finder);
  await tester.pumpAndSettle();
}

/// The back button of the page in front.
Future<void> goBack(WidgetTester tester) async {
  await tester.tap(find.byType(BackButton).hitTestable());
  await tester.pumpAndSettle();
}

/// Types into an `AppTextField` found by its key.
Future<void> type(WidgetTester tester, String key, String value) =>
    tester.enterText(find.descendant(of: find.byKey(Key(key)), matching: find.byType(TextField)), value);

Future<void> enterPin(WidgetTester tester, String pin) async {
  for (final digit in pin.split('')) {
    await tester.tap(find.byKey(Key('pin-$digit')));
    await tester.pump();
  }
  await tester.pumpAndSettle();
}

/// Sends the app to the background or brings it back, step by step as the platform does.
Future<void> background(WidgetTester tester) async {
  for (final state in [AppLifecycleState.inactive, AppLifecycleState.hidden, AppLifecycleState.paused]) {
    tester.binding.handleAppLifecycleStateChanged(state);
  }
  // No frames are drawn in the background; the next one comes with `foreground`.
}

Future<void> foreground(WidgetTester tester) async {
  for (final state in [AppLifecycleState.hidden, AppLifecycleState.inactive, AppLifecycleState.resumed]) {
    tester.binding.handleAppLifecycleStateChanged(state);
  }
  await tester.pumpAndSettle();
}

bool _fontsLoaded = false;

/// The real fonts, so that "nothing overflows" says something about the text people see.
Future<void> loadAppFonts() async {
  if (_fontsLoaded) return;
  _fontsLoaded = true;
  final cairo = FontLoader('Cairo');
  for (final weight in ['Regular', 'Medium', 'SemiBold', 'Bold', 'ExtraBold']) {
    final bytes = File('assets/fonts/Cairo-$weight.ttf').readAsBytesSync();
    cairo.addFont(Future.value(ByteData.sublistView(bytes)));
  }
  await cairo.load();
}

/// A feature as a later work package will register it: screens, widgets and quick actions by key.
Feature fixtureFeature({void Function(String key)? onAction}) {
  Widget screen(String key) => Scaffold(
    body: SafeArea(child: Text('screen:$key', key: ValueKey('screen-$key'))),
  );
  QuickAction action(String key, IconData icon, String label) =>
      QuickAction(icon: icon, labelKey: label, onSelected: (_, _) => onAction?.call(key));
  return Feature(
    key: 'fixture',
    screens: {
      for (final key in ['transactions', 'commitments', 'budgets', 'clients']) key: (_) => screen(key),
    },
    homeWidgets: {
      'safe_to_spend': (context, _) => Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(context.t('fixture.can_spend'), style: AppText.heroLabel),
          const MoneyText(Money(425000, 'EGP'), style: AppText.heroFigure),
          Text(context.t('fixture.until'), style: AppText.body.copyWith(color: AppColors.muted)),
        ],
      ),
      'balance': (context, _) => StatTile(
        label: context.t('fixture.balance'),
        child: const MoneyText(Money(1240050, 'EGP'), style: AppText.statFigure, showCurrency: false),
      ),
      'due': (context, _) => StatTile(
        label: context.t('fixture.due'),
        child: const MoneyText(Money(815000, 'EGP'), style: AppText.statFigure, showCurrency: false),
      ),
      'upcoming': (context, _) => Column(
        children: [
          SectionTitle(title: context.t('fixture.upcoming')),
          AppListCard(
            children: [
              AppListRow(
                title: context.t('fixture.phone'),
                caption: formatIsoDay(context.strings, '2026-12-25'),
                trailing: const MoneyText(Money(115000, 'EGP'), sign: MoneySign.none),
              ),
              AppListRow(
                title: context.t('fixture.client'),
                caption: formatIsoDay(context.strings, '2027-01-01'),
                trailing: const MoneyText(Money(200000, 'EGP'), sign: MoneySign.incoming),
              ),
            ],
          ),
        ],
      ),
    },
    quickActions: {
      'transaction.expense': action('transaction.expense', LucideIcons.arrowUpRight, 'fixture.spent'),
      'transaction.income': action('transaction.income', LucideIcons.arrowDownLeft, 'fixture.received'),
      'transaction.transfer': action('transaction.transfer', LucideIcons.arrowLeftRight, 'fixture.moved'),
    },
    strings: const {
      'ar': {
        'nav.transactions': 'المعاملات',
        'nav.commitments': 'الالتزامات',
        'nav.budgets': 'الميزانية',
        'nav.clients': 'العملاء',
        'fixture.can_spend': 'تقدر تصرف',
        'fixture.until': 'حتى راتبك يوم 28 ديسمبر',
        'fixture.balance': 'الرصيد',
        'fixture.due': 'الالتزامات',
        'fixture.upcoming': 'القادم',
        'fixture.phone': 'قسط الموبايل',
        'fixture.client': 'دفعة من شركة النور',
        'fixture.spent': 'صرفت',
        'fixture.received': 'استلمت',
        'fixture.moved': 'حوّلت',
      },
      'en': {
        'nav.transactions': 'Transactions',
        'nav.commitments': 'Commitments',
        'nav.budgets': 'Budgets',
        'nav.clients': 'Clients',
        'fixture.can_spend': 'You can spend',
        'fixture.until': 'until payday on Dec 28',
        'fixture.balance': 'Balance',
        'fixture.due': 'Commitments',
        'fixture.upcoming': 'Coming up',
        'fixture.phone': 'Phone installment',
        'fixture.client': 'Payment from Al Nour',
        'fixture.spent': 'Spent',
        'fixture.received': 'Received',
        'fixture.moved': 'Moved',
      },
    },
  );
}
