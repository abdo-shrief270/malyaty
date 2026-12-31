import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/contacts/presentation/contact_form_screen.dart' show addContact;

import '../../support/harness.dart';
import 'support.dart';

void main() {
  /// What can be tapped is large enough and says what it does.
  Future<void> check(WidgetTester tester) async {
    await expectLater(tester, meetsGuideline(iOSTapTargetGuideline));
    await expectLater(tester, meetsGuideline(labeledTapTargetGuideline));
  }

  for (final (small, language) in [(true, 'ar'), (false, 'en')]) {
    final how = '$language, ${small ? 'small phone' : 'usual phone'}';
    testWidgets('the lists and the two records ($how)', (tester) async {
      final handle = tester.ensureSemantics();
      final h = ContactsHarness(language: language, source: FakeAttachmentSource())
        ..knowsContact('mona')
        ..knowsDue('d1');
      await h.go(tester, 'contacts', small: small);
      await check(tester);
      await tapVisible(tester, byKey('contact-mona'));
      await check(tester);
      await tapVisible(tester, byKey('due-d1'));
      await check(tester);
      await scrollTo(tester, byKey('due-delete'));
      await check(tester);
      await goBack(tester);
      await goBack(tester);
      await tester.tap(byKey('nav-dues'));
      await tester.pumpAndSettle();
      await check(tester);
      await tapVisible(tester, byKey('dues-filter'));
      await check(tester);
      handle.dispose();
    });

    testWidgets('the forms and the picker ($how)', (tester) async {
      final handle = tester.ensureSemantics();
      final h = ContactsHarness(language: language, source: FakeAttachmentSource());
      await h.start(tester, (c) async {
        await addContact(c);
        if (c.mounted) await addDue(c);
      }, small: small);
      await check(tester);
      await scrollTo(tester, byKey('contact-notes'));
      await check(tester);
      await goBack(tester);
      await check(tester);
      await scrollTo(tester, byKey('due-notes'));
      await check(tester);
      await tapVisible(tester, byKey('due-contact'));
      await check(tester);
      handle.dispose();
    });
  }
}
