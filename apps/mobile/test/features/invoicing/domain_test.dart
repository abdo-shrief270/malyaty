import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/invoicing/domain/amounts.dart';
import 'package:malyaty/features/invoicing/domain/draft.dart';
import 'package:malyaty/features/invoicing/domain/invoice.dart';
import 'package:malyaty/features/invoicing/domain/settings.dart';

import 'support.dart';

void main() {
  group('amounts', () {
    test('a quantity is hundredths, however it is typed', () {
      expect(['1', '2.5', '2,5', '0.01', '٢٫٥', '999999999.99'].map(readQuantity), [
        100,
        250,
        250,
        1,
        250,
        99999999999,
      ]);
      expect(['', '0', '-1', '1.234', 'x', '1000000000'].map(readQuantity), everyElement(isNull));
      expect([100, 250, 5, 123456].map(quantityText), ['1', '2.50', '0.05', '1234.56']);
    });

    test('hours are rounded to two decimals, half of one up', () {
      expect([60, 50, 90, 1, 210, 10].map(hoursOf), [100, 83, 150, 2, 350, 17]);
    });

    test('a line is rounded half up in whole minor units, also where an int has no room for the product', () {
      expect(lineAmount(100, 500000), 500000);
      expect(lineAmount(83, 40000), 33200);
      expect(lineAmount(50, 1), 1);
      expect(lineAmount(49, 1), 0);
      expect(lineAmount(333, 333), 1109);
      expect(lineAmount(100, maxInvoiceAmount), maxInvoiceAmount);
      expect(lineAmount(101, maxInvoiceAmount), isNull);
      expect(lineAmount(99999999999, maxInvoiceAmount), isNull);
      expect(lineAmount(1, maxInvoiceAmount), 10000000000000);
    });

    test('a sum knows when it is too large', () {
      expect(sumOfAmounts([]), 0);
      expect(sumOfAmounts([maxInvoiceAmount - 1, 1]), maxInvoiceAmount);
      expect(sumOfAmounts([maxInvoiceAmount, 1]), isNull);
    });

    test('another currency keeps the digits that were typed', () {
      expect(withExponent(1050, from: 2, to: 3), 10500);
      expect(withExponent(10500, from: 3, to: 2), 1050);
      expect(withExponent(1000, from: 2, to: 0), 10);
      expect(withExponent(1050, from: 2, to: 0), isNull);
    });
  });

  group('a draft', () {
    InvoiceDraft draft({List<DraftLine> lines = const [DraftLine(description: 'Logo', price: 5000)]}) => InvoiceDraft(
      language: InvoiceLanguage.en,
      currency: 'EGP',
      contact: (id: 'nour', name: 'Nour'),
      lines: [...lines],
    );

    test('sends the days nobody chose as null, and nothing of what the project decides', () {
      expect(draft().toJson(), {
        'project_id': null,
        'contact_id': 'nour',
        'currency': 'EGP',
        'issued_on': null,
        'due_on': null,
        'language': 'en',
        'notes': null,
        'discount': null,
        'items': [
          {'description': 'Logo', 'quantity': '1', 'unit_amount': money(5000)},
        ],
      });
      final ofProject = (draft()..project = (id: 'site', name: 'Site')).toJson();
      expect(ofProject.keys, isNot(contains('contact_id')));
      expect(ofProject.keys, isNot(contains('currency')));
    });

    test('hours are sent without a quantity, and a stage by its id', () {
      expect(const DraftLine(description: 'Work', quantity: '3.50', price: 100, timeEntryIds: ['t1']).toJson('EGP'), {
        'description': 'Work',
        'time_entry_ids': ['t1'],
        'unit_amount': money(100),
      });
      expect(const DraftLine(description: 'Design', price: 100, milestoneId: 's1').toJson('EGP')['milestone_id'], 's1');
    });

    test('sends only what is different', () {
      final saved = FullInvoice.fromJson(invoiceJson('i3', status: 'draft', notes: 'Thanks', discount: 100));
      expect(InvoiceDraft.of(saved).changesFrom(saved), isEmpty);
      expect((InvoiceDraft.of(saved)..notes = '  ').changesFrom(saved), {'notes': null});
      expect((InvoiceDraft.of(saved)..dueOn = '2027-01-01').changesFrom(saved), {'due_on': '2027-01-01'});
      // The prices are in the other currency now.
      expect(
        (InvoiceDraft.of(saved)..currency = 'USD').changesFrom(saved).keys,
        unorderedEquals(['currency', 'discount', 'items']),
      );
    });

    test('a total is never below zero, and a line without a price counts as nothing', () {
      final some = draft(
        lines: const [
          DraftLine(description: 'a', price: 5000),
          DraftLine(description: 'b'),
        ],
      );
      expect(some.subtotal, 5000);
      expect((some..discount = 6000).total, 0);
      expect(some.lines.last.isComplete, isFalse);
      expect(const DraftLine(description: 'one\n\ntwo\nthree', price: 1).isComplete, isFalse);
    });

    test('a thousand hours fit on one invoice', () {
      expect(draft(lines: [DraftLine(timeEntryIds: List.filled(990, 't'))]).timeRoom, 10);
    });
  });

  test('days are counted as days, across a change of the clock too', () {
    expect(daysAfter('2026-04-23', 14), '2026-05-07');
    expect(daysBetween('2026-04-23', '2026-05-07'), 14);
    expect(daysBetween('2026-12-22', '2026-12-19'), -3);
  });

  test('the next number is read in its three parts', () {
    expect(readNextNumber('INV-0013'), (prefix: 'INV-', number: 13, digits: 4));
    expect(readNextNumber(' ٠٠٧ '), (prefix: '', number: 7, digits: 3));
    expect(readNextNumber('2026/12'), (prefix: '2026/', number: 12, digits: 2));
    for (final wrong in ['', 'INV', 'INV-000', 'a long prefix of more than-1']) {
      expect(readNextNumber(wrong), isNull, reason: wrong);
    }
    expect(['0', '٣٠', '365'].map(readDays), [0, 30, 365]);
    expect(['', '-1', '366', '1.5'].map(readDays), everyElement(isNull));
  });

  test('what waits is not left to pay', () {
    final invoice = FullInvoice.fromJson(
      invoiceJson(
        'i1',
        status: 'partial',
        payments: [
          paymentJson('a', 100000),
          paymentJson('b', 50000, status: 'pending'),
        ],
      ),
    );
    expect(invoice.left.amount, 350000);
    expect(invoice.hasPayments, isTrue);
  });
}
