import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:malyaty/app/locale_controller.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart';
import 'package:malyaty/features/invoicing/presentation/invoice_screen.dart';
import 'package:malyaty/features/scheduled/presentation/scheduled_item_screen.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// Whether the row of a notification shows it as unread.
Finder dotOf(String id) => find.descendant(of: byKey('notification-$id'), matching: byKey('unread-dot'));

FontWeight? weightOf(WidgetTester tester, String words) => tester.widget<Text>(find.text(words)).style?.fontWeight;

void main() {
  group('the bell', () {
    testWidgets('says how many are unread, and asks again at most once a minute', (tester) async {
      final app = NoticesHarness();
      await app.pump(tester);
      expect(count(2), findsOneWidget);
      expect(app.sent('GET /notifications/summary'), 1);

      app.notices.first['read_at'] = '2026-12-22T11:00:00Z';
      app.now = app.now.add(const Duration(seconds: 59));
      await background(tester);
      await foreground(tester);
      expect(app.sent('GET /notifications/summary'), 1);

      app.now = app.now.add(const Duration(seconds: 1));
      await background(tester);
      await foreground(tester);
      expect(app.sent('GET /notifications/summary'), 2);
      expect(count(1), findsOneWidget);
    });

    testWidgets('back after a while, when the whole app loads again, it is asked for once', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      final lists = app.sent('GET /notifications');
      final asked = app.sent('GET /notifications/summary');
      await background(tester);
      app.now = app.now.add(const Duration(minutes: 20));
      await foreground(tester);
      expect(app.sent('GET /notifications/summary'), asked + 1);
      // Nothing new: the list stays as it is.
      expect(app.sent('GET /notifications'), lists);

      app.notices = [noticeJson('n7', 'جديد'), ...app.notices];
      await background(tester);
      app.now = app.now.add(const Duration(minutes: 20));
      await foreground(tester);
      expect(app.sent('GET /notifications/summary'), asked + 2);
      expect(app.sent('GET /notifications'), lists + 1);
      expect(byKey('notification-n7'), findsOneWidget);
    });

    testWidgets('without an answer it has no number, and keeps the last one', (tester) async {
      final app = NoticesHarness()..api.fails('GET /notifications/summary', 500, 'server_error');
      await app.pump(tester);
      expect(bell, findsOneWidget);
      expect(tester.widget<Badge>(find.byType(Badge)).isLabelVisible, isFalse);

      app.api.json('GET /notifications/summary', {
        'data': {'unread': 3},
      });
      app.now = app.now.add(const Duration(minutes: 2));
      await background(tester);
      await foreground(tester);
      expect(count(3), findsOneWidget);

      app.api.offline = true;
      app.now = app.now.add(const Duration(minutes: 2));
      await background(tester);
      await foreground(tester);
      expect(count(3), findsOneWidget);
    });

    testWidgets('a late answer of another workspace says nothing in this one', (tester) async {
      final app = NoticesHarness();
      final late = Completer<void>();
      app.api.on('GET /notifications/summary', (request) async {
        if (request.headers['X-Workspace-Id'] == '01WSHOME') {
          await late.future;
          return FakeApi.jsonResponse({
            'data': {'unread': 7},
          });
        }
        return FakeApi.jsonResponse({
          'data': {'unread': 1},
        });
      });
      await app.pump(tester);
      app.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(count(1), findsOneWidget);
      late.complete();
      await tester.pumpAndSettle();
      expect(count(1), findsOneWidget);
    });
  });

  group('the list', () {
    for (final language in ['ar', 'en']) {
      for (final small in [true, false]) {
        testWidgets('today and earlier, in $language${small ? ', on a small phone with large letters' : ''}', (
          tester,
        ) async {
          final app = NoticesHarness(language: language);
          await app.openNotices(tester, small: small);
          for (final words in [
            t('notifications.today', language: language),
            t('notifications.earlier', language: language),
            t('notifications.yesterday', language: language),
          ]) {
            await scrollTo(tester, find.text(words).first);
          }
          await scrollTo(tester, find.textContaining('2025'));
          expect(tester.takeException(), isNull);
        });
      }
    }

    testWidgets('what is unread has a dot, bold words and its own word for a screen reader', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      expect(dotOf('n6'), findsOneWidget);
      expect(dotOf('n4'), findsNothing);
      expect(weightOf(tester, 'الإيجار مستحق اليوم'), FontWeight.w700);
      expect(weightOf(tester, 'الإنترنت مستحق غدًا'), FontWeight.w500);
      final semantics = tester.ensureSemantics();
      String label(String id) => tester.getSemantics(byKey('notification-$id')).label;
      expect(label('n6'), startsWith(t('notifications.unread')));
      expect(label('n4'), isNot(contains(t('notifications.unread'))));
      semantics.dispose();
    });

    testWidgets('amounts stand with their sign and are hidden with all others', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      expect(inside('notification-n6', '6,500'), findsOneWidget);
      await scrollTo(tester, byKey('notification-n2'));
      expect(inside('notification-n2', '+25,000'), findsOneWidget);
      await tester.tap(find.byType(BalanceToggleButton).hitTestable());
      await tester.pumpAndSettle();
      expect(find.textContaining('25,000', findRichText: true), findsNothing);
      expect(find.textContaining('6,500', findRichText: true), findsNothing);
    });

    testWidgets('an icon it does not know is a bell', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      await scrollTo(tester, byKey('notification-n2'));
      expect(find.descendant(of: byKey('notification-n2'), matching: find.byIcon(LucideIcons.bell)), findsOneWidget);
    });

    testWidgets('a tap marks it as read, at once and once, and opens what it is about', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      await tapKey(tester, 'notification-n6');
      expect(find.byType(ScheduledItemScreen), findsOneWidget);
      expect(app.sent('POST /notifications/n6/read'), 1);
      await goBack(tester);
      expect(dotOf('n6'), findsNothing);
      // Something may have been done there.
      expect(app.sent('GET /notifications'), 2);

      await tapKey(tester, 'notification-n5');
      expect(find.byType(InvoiceScreen), findsOneWidget);
      await goBack(tester);
      await tapKey(tester, 'notification-n6');
      expect(app.sent('POST /notifications/n6/read'), 1);
      await goBack(tester);
      expect(find.byKey(const Key('read-all')), findsNothing);
      await goBack(tester);
      expect(tester.widget<Badge>(find.byType(Badge)).isLabelVisible, isFalse);
    });

    testWidgets('a limit opens the budgets once there is a screen for them, and is only marked until then', (
      tester,
    ) async {
      Map<String, dynamic> notice() => noticeJson(
        'budget',
        'استُخدم 80% من حد البقالة',
        body: 'المصروف في ديسمبر',
        icon: 'gauge',
        amount: 480000,
        target: ('budget_month', '2026-12'),
      );
      final without = NoticesHarness(budgets: false)..notices = [notice()];
      without.notices.forEach(without.knowsNotice);
      await without.openNotices(tester);
      expect(inside('notification-budget', '4,800'), findsOneWidget);
      expect(find.byIcon(LucideIcons.gauge), findsOneWidget);
      await tapKey(tester, 'notification-budget');
      expect(byKey('notification-budget').hitTestable(), findsOneWidget);
      expect(dotOf('budget'), findsNothing);
      await tester.pumpWidget(const SizedBox());

      final app = NoticesHarness(budgets: true)..notices = [notice()];
      app.notices.forEach(app.knowsNotice);
      await app.openNotices(tester);
      await tapKey(tester, 'notification-budget');
      expect(find.text('the budgets'), findsOneWidget);
      expect(app.sent('POST /notifications/budget/read'), 1);
      // What is open belongs to the workspace it was opened in.
      app.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(find.text('the budgets'), findsNothing);
      expect(bell, findsOneWidget);
    });

    testWidgets('every kind of the contract opens, and an unknown one is only marked', (tester) async {
      final app = NoticesHarness()
        ..notices = [
          for (final kind in ['account', 'contact', 'due', 'project', 'transaction', 'rocket'])
            noticeJson(kind, kind, target: (kind, kind == 'transaction' ? 'e1' : 'salary')),
        ];
      app.notices.forEach(app.knowsNotice);
      await app.openNotices(tester);
      for (final kind in ['account', 'contact', 'due', 'project', 'transaction']) {
        await tapKey(tester, 'notification-$kind');
        expect(byKey('notification-$kind').hitTestable(), findsNothing, reason: kind);
        await goBack(tester);
      }
      await tapKey(tester, 'notification-account');
      expect(find.byType(AccountScreen), findsOneWidget);
      await goBack(tester);
      await tapKey(tester, 'notification-rocket');
      expect(byKey('notification-rocket'), findsOneWidget);
      expect(dotOf('rocket'), findsNothing);
      expect(app.sent('POST /notifications/rocket/read'), 1);
      // Nothing is left to do with it.
      await tapKey(tester, 'notification-rocket');
      expect(app.sent('POST /notifications/rocket/read'), 1);
    });

    testWidgets('one that is not available any more has no amount and opens nothing', (tester) async {
      final app = NoticesHarness()
        ..notices = [
          noticeJson('gone', 'لم يعد هذا متاحًا', isAvailable: false, amount: 100, target: ('invoice', 'inv-11')),
        ];
      app.notices.forEach(app.knowsNotice);
      await app.openNotices(tester);
      expect(find.byType(MoneyText), findsNothing);
      await tapKey(tester, 'notification-gone');
      expect(find.byType(InvoiceScreen), findsNothing);
      expect(dotOf('gone'), findsNothing);
    });

    testWidgets('when it cannot be marked it is unread again, and the list says so', (tester) async {
      final app = NoticesHarness()..notices = [noticeJson('n1', 'خبر')];
      app.api.fails('POST /notifications/n1/read', 502, '');
      await app.openNotices(tester);
      await tapKey(tester, 'notification-n1');
      expect(dotOf('n1'), findsOneWidget);
      expect(find.text(t('notifications.not_read')), findsOneWidget);
      await waitForMessage(tester);
      await goBack(tester);
      expect(count(1), findsOneWidget);
    });

    testWidgets('an answer from before the tap does not make it unread again', (tester) async {
      final app = NoticesHarness()..notices = [noticeJson('n1', 'خبر')];
      app.notices.forEach(app.knowsNotice);
      await app.openNotices(tester);
      final late = Completer<void>();
      app.api.on('GET /notifications', (_) async {
        final before = {
          'data': [noticeJson('n1', 'خبر')],
          'meta': {'next_cursor': null, 'unread': 1},
        };
        await late.future;
        return FakeApi.jsonResponse(before);
      });
      await tester.fling(find.byType(ListView).hitTestable(), const Offset(0, 400), 2000);
      for (var frame = 0; frame < 10; frame++) {
        await tester.pump(const Duration(milliseconds: 200));
      }
      expect(app.sent('GET /notifications'), 2);
      await tester.tap(byKey('notification-n1'));
      await tester.pump();
      late.complete();
      await tester.pumpAndSettle();
      expect(dotOf('n1'), findsNothing);
      await goBack(tester);
      expect(tester.widget<Badge>(find.byType(Badge)).isLabelVisible, isFalse);
    });

    testWidgets('marks all up to the newest one that is shown', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      // It came after the list: nobody has seen it.
      app.notices = [noticeJson('n7', 'جديد'), ...app.notices];
      app.knowsNotice(app.notices.first);
      await tapKey(tester, 'read-all');
      expect(app.api.lastBody('POST /notifications/read-all'), {'up_to': 'n6'});
      expect(dotOf('n6'), findsNothing);
      expect(dotOf('n7'), findsOneWidget);
      await goBack(tester);
      expect(count(1), findsOneWidget);
    });

    testWidgets('without an answer to "mark all" it says that nobody knows, and looks again', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      app.api.fails('POST /notifications/read-all', 504, '');
      await tapKey(tester, 'read-all');
      expect(find.text(t('notifications.read_all_failed')), findsOneWidget);
      expect(dotOf('n6'), findsOneWidget);
      expect(app.sent('GET /notifications'), 2);
    });

    testWidgets('loads the next page, and again when it did not come', (tester) async {
      final app = NoticesHarness()..atOnce = 4;
      await app.openNotices(tester);
      expect(byKey('notification-n1'), findsNothing);
      app.api.offline = true;
      await tapKey(tester, 'feed-more');
      expect(byKey('notification-n6'), findsOneWidget);
      app.api.offline = false;
      await tapKey(tester, 'feed-more');
      await scrollTo(tester, byKey('notification-n1'));
      expect(app.api.sent('GET /notifications').last.url.queryParameters['cursor'], '4');
      expect(byKey('feed-more'), findsNothing);
    });

    testWidgets('empty', (tester) async {
      final app = NoticesHarness()..notices = [];
      await app.openNotices(tester, small: true);
      expect(find.text(t('notifications.empty')), findsOneWidget);
      expect(byKey('read-all'), findsNothing);
    });

    testWidgets('loading, an error, and trying again', (tester) async {
      final app = NoticesHarness()..api.fails('GET /notifications', 500, 'server_error', message: 'عطل');
      await app.openNotices(tester, small: true);
      expect(find.text('عطل'), findsOneWidget);
      final late = Completer<void>();
      app.api.on('GET /notifications', (_) async {
        await late.future;
        return FakeApi.jsonResponse({
          'data': app.notices,
          'meta': {'next_cursor': null, 'unread': 2},
        });
      });
      await tester.tap(find.text(t('common.try_again')));
      await tester.pump();
      expect(find.byType(LoadingBlocks), findsOneWidget);
      late.complete();
      await tester.pumpAndSettle();
      expect(byKey('notification-n6'), findsOneWidget);
    });

    testWidgets('without a connection it shows the last answer, and none after a refusal', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      await goBack(tester);
      app.api.offline = true;
      await tester.tap(bell);
      await tester.pumpAndSettle();
      expect(byKey('notification-n6'), findsOneWidget);
      expect(find.text(t('home.offline')), findsWidgets);
      await goBack(tester);

      app.api
        ..offline = false
        ..fails('GET /notifications', 403, 'forbidden', message: 'لا يمكنك');
      await tester.tap(bell);
      await tester.pumpAndSettle();
      expect(find.text('لا يمكنك'), findsOneWidget);
      await goBack(tester);
      app.api.offline = true;
      await tester.tap(bell);
      await tester.pumpAndSettle();
      expect(byKey('notification-n6'), findsNothing);
      expect(app.kept, isNot(contains('الإيجار مستحق اليوم')));
    });

    testWidgets('closes when the workspace changes', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      app.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(byKey('notification-n6'), findsNothing);
      expect(bell, findsOneWidget);
    });

    testWidgets('is asked for again in the other language', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      app.container.read(localeProvider.notifier).set(const Locale('en'));
      await tester.pumpAndSettle();
      expect(app.sent('GET /notifications'), 2);
      expect(app.api.sent('GET /notifications').last.headers['Accept-Language'], 'en');
    });

    testWidgets('a viewer has their own', (tester) async {
      final app = NoticesHarness(permissions: viewerRights);
      await app.openNotices(tester);
      await tapKey(tester, 'read-all');
      expect(dotOf('n6'), findsNothing);
    });
  });
}
