import 'dart:math';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/contacts/contacts_feature.dart' show ContactSummary;
import 'package:malyaty/features/shared_expenses/domain/division.dart';
import 'package:malyaty/features/shared_expenses/domain/shared_expense.dart';
import 'package:malyaty/features/shared_expenses/domain/split_shares.dart';

import '../people_ledger/support.dart';

ContactSummary someone(String id) => ContactSummary.fromJson({'id': id, 'name': names[id]});

void main() {
  group('dividing, by the rule of the contract', () {
    test('what does not divide goes out one unit at a time, the first ones first', () {
      // The numbers of the API's own tests.
      expect(divideAmount(1000, [1, 1, 1]), [334, 333, 333]);
      expect(divideAmount(1000, [0, 1, 1, 1]), [0, 334, 333, 333]);
      expect(divideAmount(100, [3333, 3333, 3334]), [33, 33, 34]);
      expect(divideAmount(101, [5000, 5000]), [51, 50]);
      expect(divideAmount(2, [1, 1, 1]), [1, 1, 0]);
      expect(divideAmount(135000, [3334, 3333, 3333]), [45009, 44996, 44995]);
      // To those that lost the most by rounding down, wherever they stand.
      expect(divideAmount(100, [3333, 6667]), [33, 67]);
      expect(divideAmount(10, [1, 2, 3]), [2, 3, 5]);
      expect(divideAmount(0, [1, 1]), [0, 0]);
      expect(divideAmount(100, [0, 0]), [0, 0]);
    });

    test('the parts always add up, also where the amount times a weight is more than an int holds', () {
      final random = Random(7);
      for (var i = 0; i < 2000; i++) {
        final total = random.nextInt(1 << 32) * (1 + random.nextInt(1 << 20));
        final weights = [for (var n = 1 + random.nextInt(50); n > 0; n--) 1 + random.nextInt(wholePercent)];
        final parts = divideAmount(total, weights);
        expect(parts.fold(0, (sum, part) => sum + part), total);
        expect(parts.every((part) => part >= 0), isTrue);
      }
      expect(divideAmount(99999999999999, [5000, 5000]), [50000000000000, 49999999999999]);
    });

    test('percentages are read as people type them', () {
      for (final (text, hundredths) in [
        ('50', 5000),
        ('33.33', 3333),
        ('33.3', 3330),
        ('٣٣٫٣٣', 3333),
        ('12,5', 1250),
        (' 25 % ', 2500),
        ('100', 10000),
        ('0', 0),
        ('', null),
        ('33.333', null),
        ('100.01', null),
        ('-5', null),
        ('half', null),
      ]) {
        expect(readPercent(text), hundredths, reason: text);
      }
      expect(
        [
          for (final one in [3333, 5000, 1250, 5, 0]) percentText(one),
        ],
        ['33.33', '50', '12.50', '0.05', '0'],
      );
    });
  });

  group('who pays what', () {
    SplitShares three(int? total) => SplitShares()
      ..add(someone('mona'))
      ..add(someone('nour'))
      ..total = total;

    test('equally: the own part is one like the others', () {
      final shares = three(1000);
      expect(shares.parts, [334, 333, 333]);
      expect((shares.ownPart, shares.othersPart), (334, 666));
      expect(shares.input('EGP'), [
        {'contact_id': null},
        {'contact_id': 'mona'},
        {'contact_id': 'nour'},
      ]);
      expect(three(null).parts, [null, null, null]);
    });

    test('another way starts with what stood there before', () {
      final shares = three(135000)..setMethod(SplitMethod.percent);
      expect([for (final one in shares.others) one.percent], ['33.33', '33.33']);
      expect(shares.parts, [45009, 44996, 44995]);
      expect([for (final one in shares.input('EGP')) one['percent']], ['33.34', '33.33', '33.33']);
      shares.setMethod(SplitMethod.exact);
      expect([for (final one in shares.others) one.amount], [44996, 44995]);
      // And what somebody typed is kept.
      shares.people[1].amount = 100000;
      shares
        ..setMethod(SplitMethod.equal)
        ..setMethod(SplitMethod.exact);
      expect(shares.isOver, isTrue);
      // More than there is: nobody can say what is left for the own part.
      expect(shares.parts, [null, 100000, 44995]);
    });

    test('by amount and by percent the own part is what the others leave', () {
      final shares = three(100000)..setMethod(SplitMethod.exact);
      shares.people[1].amount = 25000;
      shares.people[2].amount = 75000;
      expect(shares.ownPart, 0);
      expect(shares.isOver, isFalse);
      expect(shares.input('EGP').first, {
        'contact_id': null,
        'amount': {'amount': 0, 'currency': 'EGP'},
      });
      shares.people[2].amount = 75001;
      expect(shares.isOver, isTrue);
      expect(shares.ownPart, isNull);
    });

    test('another currency: the amounts are typed again', () {
      final shares = SplitShares()
        ..currency = 'EGP'
        ..total = 90000
        ..add(someone('mona'))
        ..method = SplitMethod.exact;
      final mona = shares.people.last..amount = 30000;
      shares.currency = 'EGP';
      expect(mona.amount, 30000);
      shares.currency = 'JPY';
      expect(mona.amount, isNull);
    });

    test('what is wrong with a part', () {
      final shares = three(100000)..setMethod(SplitMethod.percent);
      ShareProblem? said(String percent) => shares.problemOf(shares.people[1]..percent = percent);
      expect(said(''), ShareProblem.part);
      expect(said('a'), ShareProblem.percent);
      expect(said('0'), ShareProblem.zero);
      expect(said('10'), isNull);
      // Nobody can owe less than one piastre.
      expect((three(2)).problemOf(three(2).people[0]), isNull);
      final tiny = three(2);
      expect(tiny.problemOf(tiny.people[2]), ShareProblem.zero);
    });

    test('a split that is there is taken as it is, and says whether it changed', () {
      final split = SharedExpense.fromJson(splitJson('s1'));
      final shares = SplitShares(split)..total = split.total.amount;
      expect(shares.parts, [45000, 45000, 45000]);
      expect(shares.isChanged, isFalse);
      expect(shares.isIn(split), isTrue);
      shares.remove(shares.people.last);
      expect(shares.isChanged, isTrue);
      expect(shares.parts, [67500, 67500]);
      expect(shares.isIn(split), isFalse);
      shares.add(someone('nour'));
      expect(shares.isChanged, isFalse);
    });

    test('the order of the API stays: it says who gets what is left over', () {
      final split = SharedExpense.fromJson(
        splitJson('x', parts: [part('mona', 334), part(null, 333), part('nour', 333)]),
      );
      final shares = SplitShares(split)..total = 1000;
      expect(shares.parts, [334, 333, 333]);
      expect(shares.fieldOf(shares.people.first), 'shares.0');
      expect(shares.ownPart, 333);
    });

    test('whoever paid can be without a part, and be counted in', () {
      final split = SharedExpense.fromJson(splitJson('x', parts: [part('mona', 500), part('nour', 500)]));
      final shares = SplitShares(split)..total = 1000;
      expect(shares.isWithoutMe, isTrue);
      expect(shares.parts, [0, 500, 500]);
      expect(shares.input('EGP'), hasLength(2));
      expect(shares.fieldOf(shares.people[1]), 'shares.0');
      shares.countMe();
      expect(shares.parts, [334, 333, 333]);
      expect(shares.input('EGP'), hasLength(3));
    });
  });
}
