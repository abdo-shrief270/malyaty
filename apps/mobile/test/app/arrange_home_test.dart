import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/app/shell/home_screen.dart';
import 'package:malyaty/core/api/json.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:material_ui/material_ui.dart';

import '../features/reports/support.dart';

const read = 'GET /me/ui-prefs';
const write = 'PUT /me/ui-prefs';

/// The widgets on the page for arranging, from the top.
List<String> rows(WidgetTester tester) => [
  for (final element
      in find.byKey(const ValueKey('arrange-save')).evaluate().isEmpty
          ? const <Element>[]
          : find
                .byWidgetPredicate(
                  (widget) => switch (widget.key) {
                    ValueKey(:final String value) =>
                      value.startsWith('arrange-') && ReportsHarness.allWidgets.containsKey(value.substring(8)),
                    _ => false,
                  },
                )
                .evaluate())
    (element.widget.key! as ValueKey<String>).value.substring(8),
];

void main() {
  Future<ReportsHarness> open(
    WidgetTester tester, {
    String language = 'ar',
    bool small = false,
    ReportsHarness? on,
  }) async {
    final h = on ?? ReportsHarness(language: language);
    small ? await h.pump(tester, small: true) : await h.pump(tester, size: const Size(390, 1500));
    await tapKey(tester, 'home-arrange');
    return h;
  }

  /// The places of the widgets on the home screen, from the top.
  List<String> onHome(WidgetTester tester) =>
      [
        for (final key in ['account_balances', 'recent_transactions', 'month_summary', 'top_categories'])
          if (byKey('home-widget-$key').evaluate().isNotEmpty) key,
      ]..sort(
        (a, b) =>
            tester.getTopLeft(byKey('home-widget-$a')).dy.compareTo(tester.getTopLeft(byKey('home-widget-$b')).dy),
      );

  for (final language in ['ar', 'en']) {
    testWidgets('moves, hides and saves, and keeps what this app does not know ($language)', (tester) async {
      final h = await open(tester, language: language, small: true);
      await scrollTo(tester, find.text(t('home.arrange.only_you', language: language)));
      await tapKey(tester, 'arrange-up-top_categories');
      await tapKey(tester, 'arrange-hide-account_balances');
      expect(tester.takeException(), isNull);
      await tapKey(tester, 'arrange-save');
      final sent = h.api.lastBody(write);
      expect(sent['dashboard_layout'], {
        'order': ['account_balances', 'recent_transactions', 'from_the_future', 'top_categories', 'month_summary'],
        'hidden': ['account_balances'],
      });
      expect(sent['hidden_modules'], ['zakat']);
      expect(sent['nav_order'], ['reports']);
      expect(sent['from_the_future'], {'kept': true});
      expect(find.text(t('common.saved', language: language)), findsOneWidget);
      // The home screen loads itself again.
      expect(byKey('arrange-save'), findsNothing);
      expect(byKey('home-widget-account_balances'), findsNothing);
      await scrollTo(tester, byKey('home-widget-top_categories'));
    });
  }

  testWidgets('the home screen shows them in the new order', (tester) async {
    final h = ReportsHarness();
    await h.pump(tester, size: const Size(390, 3000));
    await tapKey(tester, 'home-arrange');
    expect(rows(tester), ['account_balances', 'recent_transactions', 'month_summary', 'top_categories']);
    // The first cannot go up, nor the last down.
    expect(tester.widget<TextButton>(byKey('arrange-up-account_balances')).onPressed, isNull);
    expect(tester.widget<TextButton>(byKey('arrange-down-top_categories')).onPressed, isNull);
    await tapKey(tester, 'arrange-down-account_balances');
    await tapKey(tester, 'arrange-down-account_balances');
    expect(rows(tester), ['recent_transactions', 'month_summary', 'account_balances', 'top_categories']);
    await tapKey(tester, 'arrange-save');
    expect(onHome(tester), ['recent_transactions', 'month_summary', 'account_balances', 'top_categories']);
  });

  testWidgets('a hidden one comes from the preferences and is shown again', (tester) async {
    final h = ReportsHarness()..layout = (order: ['top_categories'], hidden: ['month_summary', 'from_the_future']);
    await open(tester, on: h);
    expect(rows(tester).first, 'top_categories');
    expect(inside('arrange-month_summary', t('home.arrange.hidden')), findsOneWidget);
    expect(byKey('arrange-from_the_future'), findsNothing);
    await tapKey(tester, 'arrange-show-month_summary');
    await tapKey(tester, 'arrange-save');
    // The one this app cannot draw stays hidden.
    expect(h.hidden, ['from_the_future']);
    expect(byKey('home-widget-month_summary'), findsOneWidget);
  });

  testWidgets('with everything hidden the way back is there', (tester) async {
    final h = ReportsHarness()..layout = (order: [], hidden: [...ReportsHarness.allWidgets.keys]);
    await h.pump(tester, small: true);
    await tapKey(tester, 'home-arrange');
    await tapKey(tester, 'arrange-show-top_categories');
    await tapKey(tester, 'arrange-save');
    await scrollTo(tester, byKey('home-widget-top_categories'));
  });

  testWidgets('the standard order is shown at once, and what was hidden meanwhile waits for "Save"', (tester) async {
    final h = ReportsHarness()..layout = (order: ['top_categories', 'month_summary'], hidden: ['account_balances']);
    await open(tester, on: h);
    await tapKey(tester, 'arrange-show-account_balances');
    await tapKey(tester, 'arrange-hide-recent_transactions');
    await tapKey(tester, 'arrange-down-top_categories');
    await tapKey(tester, 'arrange-standard');
    expect(h.order, isEmpty);
    expect(h.hidden, ['account_balances']);
    expect(find.text(t('home.arrange.standard_done')), findsOneWidget);
    // The page is still open, in the order of the API.
    expect(rows(tester), ['recent_transactions', 'month_summary', 'top_categories', 'account_balances']);
    expect(byKey('arrange-hide-account_balances'), findsOneWidget);
    expect(byKey('arrange-show-recent_transactions'), findsOneWidget);
    // Nothing to put back any more.
    expect(byKey('arrange-standard'), findsNothing);
    await waitForMessage(tester);
    await tester.tap(find.byType(CloseButton).hitTestable());
    await tester.pumpAndSettle();
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.stay'));
    await tapKey(tester, 'arrange-save');
    expect(h.hidden, ['recent_transactions']);
    expect(onHome(tester), ['month_summary', 'top_categories', 'account_balances']);
  });

  testWidgets('nothing waits after the standard order when nothing was hidden, and a load that fails can be repeated', (
    tester,
  ) async {
    final h = ReportsHarness()..layout = (order: ['top_categories'], hidden: []);
    await open(tester, on: h);
    var asked = 0;
    h.api.on(
      read,
      (_) => ++asked == 2 ? FakeApi.error(500, 'server_error', 'x') : FakeApi.jsonResponse({'data': h.prefsJson}),
    );
    await tapKey(tester, 'arrange-standard');
    expect(byKey('arrange-save'), findsNothing);
    await waitForMessage(tester);
    await tapText(tester, t('common.try_again'));
    expect(rows(tester), ['account_balances', 'recent_transactions', 'month_summary', 'top_categories']);
    await tapKey(tester, 'arrange-save');
    expect(h.api.sent(write), hasLength(1));
    expect(byKey('arrange-save'), findsNothing);
  });

  testWidgets('hiding one leaves the order to the API, so a widget that comes later has its place', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'arrange-hide-month_summary');
    await tapKey(tester, 'arrange-save');
    expect(h.order, isEmpty);
    expect(h.hidden, ['month_summary']);
  });

  test('every widget of the home screen has a name in both languages', () {
    for (final language in ['ar', 'en']) {
      final strings = AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);
      final keys = [for (final feature in featureRegistry) ...feature.homeWidgets.keys];
      expect(keys, isNotEmpty);
      for (final key in keys) {
        expect(strings.maybe('home.widget.$key'), isNotNull, reason: '$language $key');
      }
      expect(strings.t('home.widget.account_balances'), language == 'ar' ? 'رصيد الحسابات' : 'Account balances');
      expect(strings.t('accounts.tile.label'), strings.t('home.widget.account_balances'));
    }
  });

  testWidgets('saving without a change sends nothing', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'arrange-save');
    expect(h.api.sent(write), isEmpty);
    expect(byKey('arrange-save'), findsNothing);
  });

  testWidgets('what changed elsewhere in the meantime is not undone', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'arrange-hide-month_summary');
    h.prefsJson = {
      ...h.prefsJson,
      'nav_order': ['transactions'],
    };
    await tapKey(tester, 'arrange-save');
    expect(h.prefsJson['nav_order'], ['transactions']);
    expect(h.hidden, ['month_summary']);
  });

  group('when it fails', () {
    testWidgets('loading can be tried again', (tester) async {
      final h = ReportsHarness();
      h.api.fails(read, 500, 'server_error');
      await open(tester, on: h);
      expect(byKey('arrange-save'), findsNothing);
      h.api.json(read, {'data': h.prefsJson});
      await tapText(tester, t('common.try_again'));
      expect(rows(tester), hasLength(4));
    });

    testWidgets('a refused save changes nothing, says so and keeps what was arranged', (tester) async {
      final h = await open(tester);
      final before = h.prefsJson;
      h.api.fails(write, 422, 'validation_failed');
      await tapKey(tester, 'arrange-hide-month_summary');
      await tapKey(tester, 'arrange-save');
      final said = tester.widget<Text>(byKey('form-error')).data!;
      expect(said, startsWith(t('home.arrange.failed', params: {'reason': ''}).trim()));
      expect(h.prefsJson, before);
      expect(byKey('arrange-show-month_summary'), findsOneWidget);
    });

    testWidgets('without the preferences of now nothing is sent', (tester) async {
      final h = await open(tester);
      await tapKey(tester, 'arrange-hide-month_summary');
      h.api.offline = true;
      await tapKey(tester, 'arrange-save');
      expect(h.api.sent(write), isEmpty);
      expect(byKey('form-error'), findsOneWidget);
    });

    for (final (name, answer) in [
      ('a server error', () => FakeApi.error(502, 'server_error', 'No.')),
      ('an unreadable answer', () => http.Response('<html>', 200, headers: {'content-type': 'text/html'})),
      ('no answer', () => throw http.ClientException('gone')),
    ]) {
      testWidgets('$name after a save: it may have been saved, and the home shows what is true', (tester) async {
        final h = await open(tester);
        h.api.on(write, (_) {
          h.prefsJson = h.api.lastBody(write);
          return answer();
        });
        await tapKey(tester, 'arrange-hide-month_summary');
        await tapKey(tester, 'arrange-save');
        expect(tester.widget<Text>(byKey('form-error')).data, t('home.arrange.maybe'));
        final capabilities = h.container.read(capabilitiesProvider).value!;
        expect(capabilities.widgets.map((widget) => widget.key), isNot(contains('month_summary')));

        // Put back as it was, it still has to be saved: it is not that way any more.
        h.api.on(write, (_) {
          h.prefsJson = h.api.lastBody(write);
          return FakeApi.jsonResponse({'data': h.prefsJson});
        });
        await tapKey(tester, 'arrange-show-month_summary');
        await tapKey(tester, 'arrange-save');
        expect(h.hidden, isEmpty);
        expect(byKey('home-widget-month_summary'), findsOneWidget);
      });
    }
  });

  testWidgets('leaving with something unsaved asks first', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'arrange-hide-month_summary');
    await tester.tap(find.byType(CloseButton).hitTestable());
    await tester.pumpAndSettle();
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.stay'));
    expect(byKey('arrange-show-month_summary'), findsOneWidget);
    await tester.tap(find.byType(CloseButton).hitTestable());
    await tester.pumpAndSettle();
    await tapText(tester, t('leave.unsaved'));
    expect(byKey('arrange-save'), findsNothing);
    expect(h.api.sent(write), isEmpty);
  });

  testWidgets('a switch of the workspace closes it, and nothing arranged here is sent there', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'arrange-hide-month_summary');
    final late = Completer<http.Response>();
    h.api.on(read, (_) => late.future);
    await tester.tap(byKey('arrange-save'));
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('arrange-save'), findsNothing);
    late.complete(FakeApi.jsonResponse({'data': h.prefsJson}));
    await tester.pumpAndSettle();
    expect(h.api.sent(write), isEmpty);
  });

  testWidgets('a screen reader hears which one a button is about, and where it went; the focus stays', (tester) async {
    final semantics = tester.ensureSemantics();
    final said = <Object?>[];
    tester.binding.defaultBinaryMessenger.setMockDecodedMessageHandler<Object?>(SystemChannels.accessibility, (
      message,
    ) async {
      said.add(message);
      return null;
    });
    addTearDown(
      () => tester.binding.defaultBinaryMessenger.setMockDecodedMessageHandler<Object?>(
        SystemChannels.accessibility,
        null,
      ),
    );
    await open(tester, language: 'en');
    expect(find.bySemanticsLabel('Move down: This month'), findsOneWidget);
    await expectLater(tester, meetsGuideline(iOSTapTargetGuideline));
    await expectLater(tester, meetsGuideline(labeledTapTargetGuideline));
    // With the keyboard.
    final button = find.descendant(of: byKey('arrange-down-account_balances'), matching: find.byType(Text));
    Focus.of(tester.element(button)).requestFocus();
    await tester.pumpAndSettle();
    await tester.sendKeyEvent(LogicalKeyboardKey.enter);
    await tester.pumpAndSettle();
    expect(rows(tester).take(2), ['recent_transactions', 'account_balances']);
    expect(said.toString(), contains('Account balances: 2 of 4'));
    await tester.sendKeyEvent(LogicalKeyboardKey.enter);
    await tester.pumpAndSettle();
    expect(rows(tester)[2], 'account_balances');
    semantics.dispose();
  });

  test('what is not on the screen keeps its place in the layout', () {
    final next = arrangedPrefs(
      {
        'dashboard_layout': {
          'order': ['future', 'a', 'gone', 'b'],
          'hidden': ['gone', 'b'],
          'density': 'compact',
        },
        'other': 1,
      },
      offered: ['future', 'a', 'c'],
      rows: ['c', 'b', 'a'],
      hidden: {'a'},
    );
    expect(next, {
      'dashboard_layout': {
        'order': ['future', 'c', 'gone', 'b', 'a'],
        'hidden': ['gone', 'a'],
        'density': 'compact',
      },
      'other': 1,
    });
  });

  group('the order that is sent', () {
    List<Object?> of(List<String> order, List<String> hidden, List<String> rows, Set<String> wanted) {
      final next =
          arrangedPrefs(
                {
                  'dashboard_layout': {'order': order, 'hidden': hidden},
                },
                offered: ['a', 'b', 'c'],
                rows: rows,
                hidden: wanted,
              )['dashboard_layout']!
              as Map;
      return [next['order'], next['hidden']];
    }

    test('hides and shows the hero, and leaves it in its place', () {
      Map<String, dynamic> turned(List<String> hidden, Set<String> wanted) => asJson(
        arrangedPrefs(
          {
            'dashboard_layout': {
              'order': ['a', 'hero', 'b'],
              'hidden': hidden,
            },
          },
          offered: ['a', 'hero', 'b'],
          rows: ['b', 'a'],
          hidden: wanted,
          hero: 'hero',
        )['dashboard_layout'],
      );
      expect(turned([], {'hero'}), {
        'order': ['b', 'hero', 'a'],
        'hidden': ['hero'],
      });
      expect(turned(['hero', 'x'], {})['hidden'], ['x']);
    });

    test('is the one that was there when nothing moved', () {
      expect(of([], [], ['a', 'b', 'c'], {'b'}), [
        <String>[],
        ['b'],
      ]);
      expect(of(['c'], [], ['c', 'a', 'b'], {'b'}), [
        ['c'],
        ['b'],
      ]);
    });

    test('names all when one moved, and when one is shown again that had no place', () {
      expect(of([], [], ['b', 'a', 'c'], {}), [
        ['b', 'a', 'c'],
        <String>[],
      ]);
      expect(of([], ['d'], ['a', 'b', 'c', 'd'], {}), [
        ['a', 'b', 'c', 'd'],
        <String>[],
      ]);
      expect(of(['d'], ['d'], ['d', 'a', 'b', 'c'], {}), [
        ['d'],
        <String>[],
      ]);
    });
  });
}
