import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/categories/categories_feature.dart' show CategoryKind;
import 'package:malyaty/features/reports/domain/report.dart';
import 'package:malyaty/features/reports/domain/report_query.dart';
import 'package:malyaty/features/reports/presentation/parts.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show TransactionType;
import 'package:material_ui/material_ui.dart' show Locale;

import 'support.dart';

AppStrings _strings(String language) => AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);

void main() {
  group('a period', () {
    Days of(PeriodChoice choice, String today) {
      final period = ReportPeriod.of(choice, today);
      return (from: period.from, to: period.to);
    }

    test('follows the day it is', () {
      expect(of(PeriodChoice.thisMonth, '2026-12-22'), (from: '2026-12-01', to: '2026-12-31'));
      expect(of(PeriodChoice.lastMonth, '2026-12-22'), (from: '2026-11-01', to: '2026-11-30'));
      expect(of(PeriodChoice.thisYear, '2026-12-22'), (from: '2026-01-01', to: '2026-12-31'));
      expect(of(PeriodChoice.lastTwelveMonths, '2026-12-22'), (from: '2026-01-01', to: '2026-12-31'));
    });

    test('goes over the turn of a year, and knows how long a month is', () {
      expect(of(PeriodChoice.lastMonth, '2027-01-31'), (from: '2026-12-01', to: '2026-12-31'));
      expect(of(PeriodChoice.lastMonth, '2028-03-31'), (from: '2028-02-01', to: '2028-02-29'));
      expect(of(PeriodChoice.thisMonth, '2027-02-28'), (from: '2027-02-01', to: '2027-02-28'));
      expect(of(PeriodChoice.lastTwelveMonths, '2027-03-31'), (from: '2026-04-01', to: '2027-03-31'));
    });

    test('is five years at most', () {
      expect(lastDayFrom('2020-01-01'), '2024-12-31');
      expect(lastDayFrom('2021-06-15'), '2026-06-14');
      expect(lastDayFrom('2024-02-29'), '2029-02-27');
      expect(lastDayFrom('2199-01-01'), lastReportDay);
    });
  });

  group('a question', () {
    const account = (id: 'cash', name: 'Cash');
    const contact = (id: 'mona', name: 'Mona');
    const tag = (id: 't1', name: 'School');
    const category = (id: 'food', name: 'Food');
    ReportQuery query(ReportView view, {PeriodChoice choice = PeriodChoice.lastMonth}) => ReportQuery(
      view: view,
      period: ReportPeriod.of(choice, '2026-12-22'),
      interval: ReportInterval.week,
      account: account,
      contact: contact,
      tag: tag,
      category: category,
    );

    test('sends what its report takes and nothing else', () {
      const filters = {
        'filter[account_id]': 'cash',
        'filter[contact_id]': 'mona',
        'filter[tag_id]': 't1',
        'filter[category_id]': 'food',
      };
      const period = {'from': '2026-11-01', 'to': '2026-11-30'};
      expect(query(ReportView.category).parameters, {...period, 'type': 'expense', ...filters});
      expect(query(ReportView.trend).parameters, {...period, 'interval': 'week', ...filters});
      expect(query(ReportView.cashFlow).parameters, {...period, 'interval': 'week', 'filter[account_id]': 'cash'});
    });

    test('leaves the current month to the API, which knows the timezone', () {
      final asked = query(ReportView.trend, choice: PeriodChoice.thisMonth).parameters;
      expect(asked.keys, isNot(contains('from')));
      expect(asked.keys, isNot(contains('to')));
    });

    test('leads to the transactions with the same filters and the days of the answer', () {
      const days = (from: '2026-11-03', to: '2026-11-09');
      final behind = query(ReportView.trend).entries(TransactionType.income, days);
      expect((behind.from, behind.to, behind.type), (days.from, days.to, TransactionType.income));
      expect((behind.account, behind.contact, behind.tag, behind.category), (account, contact, tag, category));
      final inside = query(ReportView.category)
          .entries(TransactionType.expense, days, inside: (id: 'out', name: 'Eating out'));
      expect(inside.category?.id, 'out');
      // The row of the parent holds only what fits the filter.
      final parent = query(ReportView.category).entries(TransactionType.expense, days, row: (id: 'day', name: 'Daily'));
      expect(parent.category, category);
      final unfiltered = ReportQuery(view: ReportView.category, period: ReportPeriod.of(PeriodChoice.thisMonth, today));
      expect(unfiltered.entries(TransactionType.expense, days, row: category).category, category);
      final flow = query(ReportView.cashFlow).entries(TransactionType.income, days);
      expect((flow.account, flow.contact, flow.tag, flow.category), (account, null, null, null));
    });
  });

  group('days in words', () {
    test('this year is the same word as on the web', () {
      expect(_strings('ar').t('reports.period.thisYear'), 'هذا العام');
      expect(_strings('ar').t('reports.period.thisYear_in'), 'هذا العام');
      expect(_strings('ar').t('reports.bucket.running'), 'حتى الآن');
    });

    test('a day, a month, days of one year and of two', () {
      final (ar, en) = (_strings('ar'), _strings('en'));
      expect(plain(daysInWords(en, (from: '2026-11-05', to: '2026-11-05'))), 'on Nov 5, 2026');
      expect(plain(daysInWords(en, (from: '2026-11-01', to: '2026-11-30'))), 'in Nov 2026');
      expect(plain(daysInWords(en, (from: '2026-11-01', to: '2026-11-22'))), 'from Nov 1 to Nov 22, 2026');
      expect(plain(daysInWords(en, (from: '2025-12-30', to: '2026-01-04'))), 'from Dec 30, 2025 to Jan 4, 2026');
      expect(plain(daysInWords(ar, (from: '2026-11-01', to: '2026-11-22'))), contains('1 نوفمبر'));
      expect(daysInWords(en, (from: '', to: '')), '');
    });

    test('a bucket that is not whole or still running says so', () {
      final en = _strings('en');
      String? note(ReportInterval interval, Days days, {bool isPartial = false}) =>
          bucketNote(en, interval, days, isPartial: isPartial, today: '2026-12-22');
      expect(note(ReportInterval.month, (from: '2026-11-01', to: '2026-11-30')), isNull);
      expect(note(ReportInterval.month, (from: '2026-12-01', to: '2026-12-31')), 'So far');
      expect(note(ReportInterval.month, (from: '2026-11-10', to: '2026-11-30'), isPartial: true), contains('Nov 10'));
      expect(note(ReportInterval.week, (from: '2026-11-10', to: '2026-11-12'), isPartial: true), 'Not a whole week');
    });

    test('a share', () {
      final en = _strings('en');
      expect(plain(shareText(en, 6436, isZero: false)), '64.4%');
      expect(plain(shareText(en, 5000, isZero: false)), '50%');
      expect(plain(shareText(en, 3425, isZero: false)), '34.3%');
      expect(plain(shareText(en, 5, isZero: false)), '0.1%');
      expect(plain(shareText(en, 10000, isZero: false)), '100%');
      expect(shareText(en, 4, isZero: false), 'less than 0.1%');
      expect(plain(shareText(_strings('ar'), 4, isZero: false)), 'أقل من 0.1%');
      expect(plain(shareText(en, 0, isZero: true)), '0%');
    });
  });

  test('the biggest amounts and negative ones are read as they are', () {
    const most = 9007199254740991;
    final trend = Report.fromJson(ReportView.trend, trendJson([(0, most)])['data'] as Map<String, dynamic>);
    expect((trend as TrendReport).totals.expense.amount, most);
    expect(trend.totals.net.amount, -most);
    final flowReport = Report.fromJson(
      ReportView.cashFlow,
      cashFlowJson(totals: flow(start: -most, income: 0, expense: 0))['data'] as Map<String, dynamic>,
    );
    expect((flowReport as CashFlowReport).totals.end.amount, -most);
  });

  test('two questions are the same when everything in them is', () {
    ReportQuery make({CategoryKind kind = CategoryKind.expense}) => ReportQuery(
      view: ReportView.category,
      period: ReportPeriod.of(PeriodChoice.thisMonth, '2026-12-22'),
      kind: kind,
    );
    expect(make(), make());
    expect(make().hashCode, make().hashCode);
    expect(make(), isNot(make(kind: CategoryKind.income)));
  });
}
