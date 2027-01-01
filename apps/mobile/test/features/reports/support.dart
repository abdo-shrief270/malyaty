import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../transactions/support.dart';

export '../../support/fakes.dart' show FakeApi;
export '../../support/harness.dart' show goBack, scrollTo, tapVisible, type;
export '../transactions/support.dart'
    show allRights, byKey, entryJson, fill, inside, money, t, tapKey, tapText, today, viewerRights, waitForMessage;

const reportRights = [...allRights, 'reports.view'];
const reportViewerRights = [...viewerRights, 'reports.view'];

Map<String, dynamic> days(String from, String to) => {'from': from, 'to': to};

Map<String, dynamic> categoryJson(String id, String name, {String? icon, String? color, bool archived = false}) => {
  'id': id,
  'name': name,
  'icon': icon,
  'color': color,
  'is_archived': archived,
};

final food = categoryJson('food', 'الطعام', icon: 'utensils', color: '#C2410C');
final home = categoryJson('home', 'البيت', icon: 'house', color: '#1D55E8');

Map<String, dynamic> entry(
  Map<String, dynamic>? category,
  int amount,
  int share, {
  int? own,
  List<Map<String, dynamic>> children = const [],
}) => {
  'category': category,
  'amount': money(amount),
  'share': share,
  'own_amount': money(own ?? amount),
  'children': children,
};

Map<String, dynamic> child(Map<String, dynamic> category, int amount, int share) => {
  'category': category,
  'amount': money(amount),
  'share': share,
};

List<Map<String, dynamic>> someEntries() => [
  entry(
    food,
    800000,
    6436,
    own: 100000,
    children: [
      child(categoryJson('out', 'مطاعم ومقاهٍ', icon: 'coffee', color: '#C2410C'), 500000, 4023),
      child(categoryJson('shop', 'بقالة', icon: 'shopping-cart', color: '#C2410C', archived: true), 200000, 1609),
    ],
  ),
  entry(home, 442950, 3564),
  entry(null, 50, 0),
];

Map<String, dynamic> byCategoryJson({
  String from = '2026-12-01',
  String to = '2026-12-31',
  String type = 'expense',
  int total = 1243000,
  int before = 1323000,
  String beforeCurrency = 'EGP',
  Map<String, dynamic>? beforeDays,
  List<Map<String, dynamic>>? categories,
}) => {
  'data': {
    'period': days(from, to),
    'type': type,
    'total': money(total),
    'previous': {...beforeDays ?? days('2026-11-01', '2026-11-22'), 'total': money(before, beforeCurrency)},
    'categories': categories ?? someEntries(),
  },
};

Map<String, dynamic> inOut(int income, int expense) => {
  'income': money(income),
  'expense': money(expense),
  'net': money(income - expense),
};

/// The first and the last day of the month [offset] months after January 2026.
({String from, String to}) monthDays(int offset) {
  String day(DateTime d) => d.toIso8601String().substring(0, 10);
  return (from: day(DateTime.utc(2026, 1 + offset, 1)), to: day(DateTime.utc(2026, 2 + offset, 0)));
}

/// A trend of [figures], the last one in December 2026.
Map<String, dynamic> trendJson(
  List<(int, int)> figures, {
  String interval = 'month',
  int partial = -1,
  List<({String from, String to})>? buckets,
}) {
  final at = buckets ?? [for (var i = 0; i < figures.length; i++) monthDays(12 - figures.length + i)];
  final (income, expense) = figures.fold((0, 0), (sum, each) => (sum.$1 + each.$1, sum.$2 + each.$2));
  return {
    'data': {
      'period': days(at.first.from, at.last.to),
      'interval': interval,
      'totals': inOut(income, expense),
      'buckets': [
        for (final (i, (income, expense)) in figures.indexed)
          {...days(at[i].from, at[i].to), 'is_partial': i == partial, ...inOut(income, expense)},
      ],
    },
  };
}

List<(int, int)> aYear() => [
  for (var i = 0; i < 12; i++) (900000 + (i % 4) * 150000, i == 5 ? 0 : 500000 + (i * 7 % 5) * 220000),
];

Map<String, dynamic> flow({
  int start = 1000000,
  int opening = 0,
  int income = 900000,
  int expense = 650000,
  int loansIn = 0,
  int loansOut = 0,
  int movedIn = 0,
  int movedOut = 0,
  int rate = 0,
}) => {
  'start_balance': money(start),
  'opening_balances': money(opening),
  'income': money(income),
  'expense': money(expense),
  'loans_in': money(loansIn),
  'loans_out': money(loansOut),
  'moved_in': money(movedIn),
  'moved_out': money(movedOut),
  'rate_difference': money(rate),
  'end_balance': money(start + opening + income - expense + loansIn - loansOut + movedIn - movedOut + rate),
};

Map<String, dynamic> cashFlowJson({
  String from = '2026-12-01',
  String to = '2026-12-31',
  String interval = 'month',
  Map<String, dynamic>? totals,
  List<Map<String, dynamic>>? buckets,
  List<String> missing = const [],
  bool converted = false,
}) => {
  'data': {
    'period': days(from, to),
    'interval': interval,
    'is_converted': converted || missing.isNotEmpty,
    'missing_currencies': missing,
    'totals': totals ?? flow(),
    'buckets':
        buckets ??
        [
          {...days(from, to), 'is_partial': false, ...totals ?? flow()},
        ],
  },
};

Map<String, dynamic> monthSummaryJson({int income = 900000, int expense = 1243000, int before = 1323000}) => {
  'period': days('2026-12-01', '2026-12-22'),
  ...inOut(income, expense),
  'previous': {'period': days('2026-11-01', '2026-11-22'), ...inOut(850000, before)},
};

Map<String, dynamic> topCategoriesJson({List<Map<String, dynamic>>? entries, bool rest = true}) => {
  'period': days('2026-12-01', '2026-12-22'),
  'total': money(1243000),
  'categories':
      entries ??
      [
        child(food, 800000, 6436),
        child(home, 400000, 3218),
        {...child(food, 40000, 322), 'category': null},
      ],
  'rest': rest ? {'count': 4, 'amount': money(3000), 'share': 24} : null,
};

/// Every feature, with an API that has reports, the dashboard and the preferences.
class ReportsHarness extends EntriesHarness {
  ReportsHarness({super.language, super.permissions = reportRights}) {
    api
      ..on('GET /reports/by-category', (r) => _ofHome(r, byCategoryJson(type: r.url.queryParameters['type']!)))
      ..on('GET /reports/trend', (r) => _ofHome(r, trendJson(aYear())))
      ..on('GET /reports/cash-flow', (r) => _ofHome(r, cashFlowJson()))
      ..on('GET /dashboard', (r) {
        final keys = r.url.queryParameters['keys']!.split(',');
        return FakeApi.jsonResponse({
          'widgets': [
            for (final key in keys) {'key': key, 'data': widgets[key]},
          ],
        });
      })
      ..on('GET /me/ui-prefs', (_) => FakeApi.jsonResponse({'data': prefsJson}))
      ..on('PUT /me/ui-prefs', (_) {
        prefsJson = api.lastBody('PUT /me/ui-prefs');
        return FakeApi.jsonResponse({'data': prefsJson});
      });
  }

  http.Response _ofHome(http.Request request, Map<String, dynamic> body) => FakeApi.jsonResponse(
    request.headers['X-Workspace-Id'] == '01WSHOME' ? body : byCategoryJson(total: 0, categories: []),
  );

  Map<String, dynamic> widgets = {'month_summary': monthSummaryJson(), 'top_categories': topCategoriesJson()};

  static const allWidgets = {
    'account_balances': 'sm',
    'recent_transactions': 'md',
    'from_the_future': 'md',
    'month_summary': 'md',
    'top_categories': 'md',
  };

  Map<String, dynamic> prefsJson = {
    'hidden_modules': ['zakat'],
    'dashboard_layout': {'order': <String>[], 'hidden': <String>[]},
    'nav_order': ['reports'],
    'quick_actions': <String>[],
    'from_the_future': {'kept': true},
  };

  List<String> get order => [...(prefsJson['dashboard_layout'] as Map)['order'] as List];
  List<String> get hidden => [...(prefsJson['dashboard_layout'] as Map)['hidden'] as List];
  set layout(({List<String> order, List<String> hidden}) layout) => prefsJson = {
    ...prefsJson,
    'dashboard_layout': {'order': layout.order, 'hidden': layout.hidden},
  };

  /// As the API builds it: the ordered ones first, without the hidden ones.
  @override
  Map<String, dynamic> capabilities(String workspace) {
    final keys = [
      ...order.where(allWidgets.containsKey),
      ...allWidgets.keys.where((key) => !order.contains(key)),
    ].where((key) => !hidden.contains(key));
    final sees = permissions.contains('reports.view');
    return {
      ...super.capabilities(workspace),
      'nav': [
        {'key': 'dashboard', 'route': '/app', 'icon': 'home'},
        {'key': 'transactions', 'route': '/app/transactions', 'icon': 'arrow-left-right'},
        if (sees) {'key': 'reports', 'route': '/app/reports', 'icon': 'chart-pie'},
      ],
      'widgets': [
        for (final key in keys)
          if (sees || !const {'month_summary', 'top_categories'}.contains(key)) {'key': key, 'size': allWidgets[key]},
      ],
    };
  }

  /// Starts the app and opens the reports.
  Future<void> openReports(WidgetTester tester, {String? view, bool small = true, Size? size}) async {
    size == null ? await pump(tester, small: small) : await pump(tester, size: size);
    await tester.tap(byKey('nav-reports'));
    await tester.pumpAndSettle();
    if (view != null) await tapKey(tester, 'report-view-$view');
  }

  /// The app started again on the same phone without a connection, on the day [now].
  Future<ReportsHarness> restartOffline(WidgetTester tester, {DateTime? now}) async {
    await tester.pumpWidget(const SizedBox());
    final again = ReportsHarness(language: language, permissions: permissions);
    if (now != null) again.now = now;
    again.prefs.values.addAll(prefs.values);
    again.secure.values.addAll(secure.values);
    again.api.offline = true;
    await again.pump(tester);
    return again;
  }

  Map<String, String> asked(String report) => api.sent('GET /reports/$report').last.url.queryParameters;
}

/// The words of the sentence a report starts with, without the marks and spaces that only lay it out.
String sentence(WidgetTester tester, [String key = 'report-sentence']) => plain(tester.widget<Text>(byKey(key)).data!);

String plain(String text) => text.replaceAll(RegExp('[\u2066\u2069]'), '').replaceAll('\u00A0', ' ');
