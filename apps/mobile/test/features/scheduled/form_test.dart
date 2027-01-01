import 'dart:async';
import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/scheduled/presentation/scheduled_form_screen.dart';
import 'package:malyaty/features/scheduled/presentation/scheduled_item_screen.dart';
import 'package:malyaty/features/scheduled/presentation/scheduled_screen.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const _add = 'POST /scheduled-items';
const _change = 'PATCH /scheduled-items/rent';
const _preview = 'POST /scheduled-items/preview';

void main() {
  Future<ScheduledHarness> add(WidgetTester tester, {ScheduledHarness? h, bool small = false}) async {
    final harness = h ?? ScheduledHarness();
    await harness.start(tester, addScheduled, small: small);
    return harness;
  }

  Future<ScheduledHarness> edit(WidgetTester tester, {ScheduledHarness? h, String id = 'rent'}) async {
    final harness = h ?? ScheduledHarness();
    await harness.openItem(tester, id);
    await tapKey(tester, 'item-edit');
    return harness;
  }

  Future<void> choose(WidgetTester tester, String key, String words) async {
    await tapKey(tester, key);
    await tapText(tester, words);
  }

  testWidgets('the usual one needs a name and an amount, and opens after it is added', (tester) async {
    final h = await add(tester);
    // What is wrong is said before anything is sent.
    await tapKey(tester, 'scheduled-save');
    expect(find.text(t('scheduled.form.missing.title')), findsOneWidget);
    expect(find.text(t('validation.required')), findsOneWidget);
    expect(h.api.sent(_add), isEmpty);

    await fill(tester, 'scheduled-title', 'الإيجار');
    await fill(tester, 'scheduled-amount EGP', '٨٠٠٠');
    await scrollTo(tester, byKey('scheduled-preview'));
    expect(inside('scheduled-preview', '1 يناير 2027'), findsOneWidget);
    await tapKey(tester, 'scheduled-save');
    expect(h.api.lastBody(_add), {
      'kind': 'recurring_expense',
      'title': 'الإيجار',
      'amount': money(800000),
      'account_id': 'cash',
      'category_id': null,
      'contact_id': null,
      'posting_mode': 'confirm',
      'schedule': {
        'frequency': 'monthly',
        'interval': 1,
        'starts_on': today,
        'ends_on': null,
        'total_occurrences': null,
      },
    });
    expect(find.text(t('scheduled.added')), findsOneWidget);
    expect(find.byType(ScheduledItemScreen), findsOneWidget);
    // What is due today is recorded a moment later: the days and the balances are asked for once more.
    final asked = h.api.sent('GET /accounts').length;
    await tester.pump(const Duration(seconds: 3));
    await tester.pumpAndSettle();
    expect(h.api.sent('GET /accounts').length, greaterThan(asked));
  });

  testWidgets('a salary with everything', (tester) async {
    final h = await add(tester);
    await tapKey(tester, 'kind-salary');
    expect(find.widgetWithText(TextField, t('scheduled.kinds.salary')), findsOneWidget);
    // The suggested name goes with its kind.
    await tapKey(tester, 'kind-recurring_income');
    expect(find.widgetWithText(TextField, t('scheduled.kinds.salary')), findsNothing);
    await tapKey(tester, 'kind-salary');
    await fill(tester, 'scheduled-amount EGP', '25000');
    expect(find.text(t('scheduled.form.account.inflow')), findsOneWidget);
    await choose(tester, 'scheduled-account', 'حساب الراتب');
    await tapKey(tester, 'scheduled-often');
    await tapText(tester, t('scheduled.usual.other'));
    await fill(tester, 'scheduled-every', '٣');
    await choose(tester, 'scheduled-unit', t('scheduled.units.weekly'));
    await tapKey(tester, 'mode-auto');
    await tapKey(tester, 'scheduled-more');
    await choose(tester, 'scheduled-end', t('scheduled.ends.after'));
    await fill(tester, 'scheduled-times', '12');
    await choose(tester, 'scheduled-contact', 'شركة النور');
    await tapKey(tester, 'scheduled-save');
    final body = h.api.lastBody(_add);
    expect(body['kind'], 'salary');
    expect(body['title'], t('scheduled.kinds.salary'));
    expect(body['account_id'], 'salary');
    expect(body['posting_mode'], 'auto');
    expect(body['contact_id'], 'nour');
    expect(body['schedule'], {
      'frequency': 'weekly',
      'interval': 3,
      'starts_on': today,
      'ends_on': null,
      'total_occurrences': 12,
    });
  });

  testWidgets('numbers, the end and the first day are checked where they stand', (tester) async {
    final h = await add(tester);
    await fill(tester, 'scheduled-title', 'النت');
    await fill(tester, 'scheduled-amount EGP', '450');
    await choose(tester, 'scheduled-often', t('scheduled.usual.other'));
    await fill(tester, 'scheduled-every', '400');
    await tapKey(tester, 'scheduled-more');
    await choose(tester, 'scheduled-end', t('scheduled.ends.on'));
    // Folded away, and still seen when it is wrong.
    await tapKey(tester, 'scheduled-more');
    expect(byKey('scheduled-last-day'), findsNothing);
    await tapKey(tester, 'scheduled-save');
    expect(h.api.sent(_add), isEmpty);
    expect(find.text(t('scheduled.form.missing.interval', params: {'most': 366})), findsOneWidget);
    expect(inside('scheduled-last-day', t('validation.required')), findsOneWidget);
    await choose(tester, 'scheduled-end', t('scheduled.ends.after'));
    await fill(tester, 'scheduled-times', '1201');
    await tapKey(tester, 'scheduled-save');
    expect(find.text(t('scheduled.form.missing.times', params: {'most': 1200})), findsOneWidget);
  });

  testWidgets('a bill that changes is always asked for', (tester) async {
    final h = await add(tester);
    await tapKey(tester, 'mode-auto');
    await tapKey(tester, 'kind-variable_bill');
    expect(byKey('mode-auto'), findsNothing);
    expect(find.text(t('scheduled.form.estimate')), findsOneWidget);
    expect(find.text(t('scheduled.form.estimate_hint')), findsOneWidget);
    await fill(tester, 'scheduled-title', 'الكهرباء');
    await fill(tester, 'scheduled-amount EGP', '650');
    await tapKey(tester, 'scheduled-save');
    expect(h.api.lastBody(_add)['posting_mode'], 'confirm');
  });

  testWidgets('each way the money goes keeps its own category', (tester) async {
    await add(tester);
    await choose(tester, 'scheduled-category', 'بقالة');
    expect(inside('scheduled-category', 'بقالة'), findsOneWidget);
    await tapKey(tester, 'kind-salary');
    expect(inside('scheduled-category', t('categories.pick_none')), findsOneWidget);
    await tapKey(tester, 'kind-subscription');
    expect(inside('scheduled-category', 'بقالة'), findsOneWidget);
  });

  testWidgets('another currency asks for the amount again', (tester) async {
    await add(tester);
    await fill(tester, 'scheduled-amount EGP', '100');
    await choose(tester, 'scheduled-account', 'توفير بالدولار');
    expect(byKey('scheduled-amount USD'), findsOneWidget);
    expect(find.text(t('scheduled.form.currency_changed')), findsOneWidget);
  });

  testWidgets('a private account makes it private, and says so to who is not alone', (tester) async {
    await add(tester, h: ScheduledHarness(members: 2));
    expect(byKey('scheduled-private'), findsNothing);
    await choose(tester, 'scheduled-account', 'محفظة الهاتف');
    expect(find.text(t('scheduled.form.private')), findsOneWidget);
  });

  testWidgets('somebody alone is not told about others', (tester) async {
    await add(tester, h: ScheduledHarness(members: 1));
    await choose(tester, 'scheduled-account', 'محفظة الهاتف');
    expect(byKey('scheduled-private'), findsNothing);
  });

  testWidgets('what was private and gets a shared account is seen from now on', (tester) async {
    await edit(tester, id: 'gym');
    expect(byKey('scheduled-becomes-shared'), findsNothing);
    await choose(tester, 'scheduled-account', 'نقدية البيت');
    expect(byKey('scheduled-becomes-shared'), findsOneWidget);
  });

  testWidgets('the next days follow the choices, a late answer does not, and without one the form is just as good', (
    tester,
  ) async {
    final h = await add(tester);
    expect(h.api.sent(_preview), hasLength(1));
    final late = Completer<http.Response>();
    h.api.on(_preview, (_) => late.future);
    await choose(tester, 'scheduled-often', t('scheduled.rhythm.yearly.one'));
    h.api.json(_preview, {
      'data': {
        'days': ['2026-12-29'],
        'count': 1,
        'last_on': '2026-12-29',
      },
    });
    await choose(tester, 'scheduled-often', t('scheduled.rhythm.weekly.one'));
    late.complete(FakeApi.jsonResponse({'data': h.preview}));
    await tester.pumpAndSettle();
    await scrollTo(tester, byKey('scheduled-preview'));
    expect(inside('scheduled-preview', '29 ديسمبر 2026'), findsOneWidget);
    expect(inside('scheduled-preview', '1 يناير 2027'), findsNothing);
    h.api.json(_preview, {
      'data': {'days': <String>[], 'count': 0, 'last_on': null},
    });
    await choose(tester, 'scheduled-often', t('scheduled.rhythm.monthly.one'));
    expect(find.text(t('scheduled.form.no_days')), findsOneWidget);
    h.api.offline = true;
    await choose(tester, 'scheduled-often', t('scheduled.rhythm.weekly.two'));
    expect(byKey('scheduled-preview'), findsNothing);
    expect(byKey('form-error'), findsNothing);
    // While a number is typed the API is asked once.
    h.api.offline = false;
    await choose(tester, 'scheduled-often', t('scheduled.usual.other'));
    final asked = h.api.sent(_preview).length;
    await type(tester, 'scheduled-every', '1');
    await tester.pump(const Duration(milliseconds: 100));
    await type(tester, 'scheduled-every', '10');
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pumpAndSettle();
    expect(h.api.sent(_preview), hasLength(asked + 1));
    expect((jsonDecode(h.api.sent(_preview).last.body) as Map)['interval'], 10);
  });

  testWidgets('a lost answer says so, and trying again adds it once', (tester) async {
    final h = await add(tester);
    await fill(tester, 'scheduled-title', 'الإيجار');
    await fill(tester, 'scheduled-amount EGP', '8000');
    var isLost = true;
    final body = <String>[];
    final keys = <String?>[];
    h.api.on(_add, (request) {
      body.add(request.body);
      keys.add(request.headers['Idempotency-Key']);
      if (isLost) throw http.ClientException('lost');
      return FakeApi.jsonResponse({'data': h.itemOf('rent')}, 201);
    });
    await tapKey(tester, 'scheduled-save');
    expect(find.text(t('scheduled.unsure.lost')), findsOneWidget);
    await tapKey(tester, 'unsure-look');
    expect(find.byType(ScheduledScreen), findsOneWidget);
    await goBack(tester);
    isLost = false;
    await tapKey(tester, 'scheduled-save');
    expect(find.byType(ScheduledItemScreen), findsOneWidget);
    expect(body.toSet(), hasLength(1));
    expect(keys.toSet(), hasLength(1));
  });

  testWidgets('one that is stuck is added as something new only on purpose', (tester) async {
    final h = await add(tester, small: true);
    await fill(tester, 'scheduled-title', 'الإيجار');
    await fill(tester, 'scheduled-amount EGP', '8000');
    h.api.fails(_add, 500, 'server_error');
    await tapKey(tester, 'scheduled-save');
    expect(find.text(t('scheduled.unsure.stuck')), findsOneWidget);
    await tapKey(tester, 'scheduled-save');
    expect({for (final request in h.api.sent(_add)) request.headers['Idempotency-Key']}, hasLength(1));
    await tapKey(tester, 'unsure-again');
    expect({for (final request in h.api.sent(_add)) request.headers['Idempotency-Key']}, hasLength(2));
  });

  testWidgets('what the API refuses stands at its field, or over the button', (tester) async {
    final h = await add(tester);
    await fill(tester, 'scheduled-title', 'الإيجار');
    await fill(tester, 'scheduled-amount EGP', '8000');
    h.api.fails(
      _add,
      422,
      'validation_failed',
      details: {
        'fields': {
          'schedule.starts_on': ['مضى هذا اليوم.'],
        },
      },
    );
    await tapKey(tester, 'scheduled-save');
    expect(inside('scheduled-day', 'مضى هذا اليوم.'), findsOneWidget);
    expect(find.text(t('error.validation')), findsOneWidget);
    h.api.fails(_add, 409, 'scheduled_limit_reached', message: 'وصلت إلى الحد.');
    await tapKey(tester, 'scheduled-save');
    expect(find.text('وصلت إلى الحد.'), findsOneWidget);
  });

  testWidgets('of an item that keeps its days, only what is still to come is named and counted', (tester) async {
    final h = ScheduledHarness();
    h
      ..changeItem('rent', {
        'schedule': {
          ...h.itemOf('rent')['schedule'] as Map<String, dynamic>,
          'total_occurrences': 12,
          'last_on': '2027-09-01',
          // The one in January is paid already.
          'continues_on': '2027-02-01',
        },
      })
      ..preview = {
        'days': ['2027-01-01', '2027-02-01', '2027-03-01', '2027-04-01'],
        'count': 12,
        'last_on': '2027-09-01',
      };
    await edit(tester, h: h);
    await scrollTo(tester, byKey('scheduled-preview'));
    expect(inside('scheduled-preview', '1 يناير 2027'), findsNothing);
    expect(inside('scheduled-preview', '1 فبراير 2027'), findsOneWidget);
    final until = t('scheduled.form.until', params: {'count': 8, 'date': '1 سبتمبر 2027'});
    expect(inside('scheduled-preview', until), findsOneWidget);
  });

  testWidgets('a change sends only what is different', (tester) async {
    final h = await edit(tester);
    expect(find.text(t('scheduled.form.edit_text')), findsOneWidget);
    // Money out never becomes money in.
    expect(byKey('kind-salary'), findsNothing);
    await fill(tester, 'scheduled-title', 'إيجار الشقة');
    await tapKey(tester, 'scheduled-save');
    expect(h.api.lastBody(_change), {'title': 'إيجار الشقة'});
    expect(find.text(t('common.saved')), findsOneWidget);
    expect(find.text('إيجار الشقة'), findsOneWidget);
  });

  testWidgets('another end keeps the days, another rhythm plans them anew', (tester) async {
    final h = await edit(tester);
    await tapKey(tester, 'scheduled-more');
    await choose(tester, 'scheduled-end', t('scheduled.ends.after'));
    expect(find.text(t('scheduled.form.times_from', params: {'date': '1 أكتوبر 2026'})), findsOneWidget);
    await fill(tester, 'scheduled-times', '24');
    await tapKey(tester, 'scheduled-save');
    expect(h.api.lastBody(_change), {
      'schedule': {
        'frequency': 'monthly',
        'interval': 1,
        'starts_on': '2026-10-01',
        'ends_on': null,
        'total_occurrences': 24,
      },
    });
    await waitForMessage(tester);
    await tapKey(tester, 'item-edit');
    await choose(tester, 'scheduled-often', t('scheduled.rhythm.weekly.one'));
    await tapKey(tester, 'scheduled-save');
    final schedule = h.api.lastBody(_change)['schedule'] as Map;
    expect(schedule['frequency'], 'weekly');
    expect(schedule['starts_on'], '2027-01-01');
    expect(schedule['total_occurrences'], 24);
  });

  testWidgets('nothing changed: nothing is sent', (tester) async {
    final h = await edit(tester);
    await tapKey(tester, 'scheduled-save');
    expect(h.api.sent(_change), isEmpty);
    expect(find.text(t('scheduled.form.edit_title')), findsNothing);
  });

  testWidgets('a change whose answer is lost counts when it was saved, and asks to save again when not', (
    tester,
  ) async {
    final h = await edit(tester);
    await fill(tester, 'scheduled-title', 'إيجار الشقة');
    h.api.on(_change, (_) => throw http.ClientException('lost'));
    await tapKey(tester, 'scheduled-save');
    expect(find.text(t('scheduled.unsure.change')), findsOneWidget);
    // A refusal says nothing about the change before it.
    h.api.fails(_change, 422, 'validation_failed');
    await tapKey(tester, 'scheduled-save');
    expect(find.text(t('scheduled.unsure.change')), findsOneWidget);
    h.api.on(_change, (request) {
      h.apply('rent', jsonDecode(request.body) as Map<String, dynamic>);
      throw http.ClientException('lost');
    });
    await tapKey(tester, 'scheduled-save');
    expect(find.text(t('common.saved')), findsOneWidget);
    expect(find.text(t('scheduled.form.edit_title')), findsNothing);
  });

  testWidgets('what somebody else changed is taken over, and what was typed stays', (tester) async {
    final h = await edit(tester);
    await fill(tester, 'scheduled-title', 'إيجار الشقة');
    h
      ..apply('rent', {'amount': money(900000), 'title': 'سكن'})
      ..api.fails(_change, 409, 'scheduled_item_changed', message: 'تغيّر في هذه اللحظة.');
    await tapKey(tester, 'scheduled-save');
    expect(find.text('تغيّر في هذه اللحظة.'), findsOneWidget);
    expect(find.widgetWithText(TextField, 'إيجار الشقة'), findsOneWidget);
    h.knowsItem('rent');
    await tapKey(tester, 'scheduled-save');
    // The amount of the other person is no change of this one.
    expect(h.api.lastBody(_change), {'title': 'إيجار الشقة'});
  });

  testWidgets('nothing was entered: leaving asks nothing', (tester) async {
    await add(tester);
    await goBack(tester);
    expect(find.text(t('scheduled.form.add_title')), findsNothing);
  });

  testWidgets('leaving asks, and tells how it went', (tester) async {
    final h = await add(tester);
    await fill(tester, 'scheduled-title', 'الإيجار');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.stay'));
    await fill(tester, 'scheduled-amount EGP', '8000');
    final answer = Completer<http.Response>();
    h.api.on(_add, (_) => answer.future);
    await tester.tap(byKey('scheduled-save'));
    await tester.pump();
    await tester.tap(find.byType(BackButton).hitTestable());
    await tester.pump(const Duration(milliseconds: 400));
    await tester.tap(find.text(t('leave.go')));
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pump(const Duration(milliseconds: 400));
    answer.complete(FakeApi.error(500, 'server_error', ''));
    await tester.pumpAndSettle();
    expect(find.text(t('leave.maybe_saved')), findsOneWidget);
  });

  testWidgets('the form and what is open over it close with the workspace', (tester) async {
    final h = await add(tester);
    await fill(tester, 'scheduled-title', 'سر البيت');
    await tapKey(tester, 'scheduled-often');
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('scheduled-title'), findsNothing);
    expect(find.text(t('scheduled.usual.other')), findsNothing);
  });

  testWidgets('the amount of what exists stays hidden until somebody wants to change it', (tester) async {
    await edit(tester, h: ScheduledHarness()..hideBalances());
    expect(byKey('scheduled-amount EGP'), findsNothing);
    await tapKey(tester, 'scheduled-amount-hidden');
    expect(byKey('scheduled-amount EGP'), findsOneWidget);
  });

  testWidgets('a problem under more details is brought into view', (tester) async {
    await add(tester);
    await fill(tester, 'scheduled-title', 'الإيجار');
    await fill(tester, 'scheduled-amount EGP', '8000');
    await tapKey(tester, 'scheduled-more');
    await choose(tester, 'scheduled-end', t('scheduled.ends.after'));
    await tapKey(tester, 'scheduled-save');
    await tester.pumpAndSettle();
    final problem = find.text(t('scheduled.form.missing.times', params: {'most': 1200}));
    expect(problem.hitTestable(), findsOneWidget);
    expect(tester.getBottomLeft(problem).dy, lessThan(tester.getTopLeft(byKey('form-error')).dy));
  });

  testWidgets('without the neighbouring modules only their rows are missing', (tester) async {
    final h = await add(
      tester,
      h: ScheduledHarness(
        permissions: [
          for (final right in everyRight)
            if (!right.startsWith('contacts.') && !right.startsWith('categories.')) right,
        ],
      ),
    );
    expect(byKey('scheduled-category'), findsNothing);
    await tapKey(tester, 'scheduled-more');
    expect(byKey('scheduled-end'), findsOneWidget);
    expect(byKey('scheduled-contact'), findsNothing);
    expect(h.api.sent('GET /contacts'), isEmpty);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('fits a small phone with large text ($language)', (tester) async {
      await add(tester, h: ScheduledHarness(language: language), small: true);
      await tapKey(tester, 'kind-variable_bill');
      await choose(tester, 'scheduled-often', t('scheduled.usual.other', language: language));
      await tapKey(tester, 'scheduled-more');
      await choose(tester, 'scheduled-end', t('scheduled.ends.after', language: language));
      await tapKey(tester, 'scheduled-save');
      await scrollTo(tester, byKey('scheduled-contact'));
      expect(tester.takeException(), isNull);
    });
  }
}
