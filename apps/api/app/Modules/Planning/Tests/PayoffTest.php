<?php

use App\Modules\CreditCards\Support\StatementState;
use App\Modules\Planning\Debts\CardTerms;
use App\Modules\Planning\Debts\Debt;
use App\Modules\Planning\Debts\Payoff;

/** A card that asks for 5% and never less than `$least`. */
function plannedCard(int $left, string $interest = '3', int $least = 40000, string $from = '2027-01-05', int $paid = 0, int $since = 0, string $percent = '5'): Debt
{
    return new Debt('card', ['type' => 'credit_card', 'id' => 'card'], 'Card', 'EGP', $left, monthly: $least, card: new CardTerms(
        $interest, $percent, max(StatementState::least($left - $since + $paid, $percent), $least), $least, $from, $paid, $since,
    ));
}

/** Equal payments, one a month. */
function plannedParts(int $each, int $count, string $first = '2027-01-15', int $interest = 0, string $kind = 'installment', bool $onWhatIsLeft = false, int $fee = 0): Debt
{
    $payments = array_map(fn (int $at): array => ['left' => $each * ($count - $at), 'interest' => $interest, 'on' => date('Y-m-d', strtotime("{$first} +{$at} months"))], range(0, $count - 1));

    return new Debt($kind, ['type' => 'scheduled_item', 'id' => $kind], $kind, 'EGP', $each * $count, monthly: $each + $interest, payments: $payments, onWhatIsLeft: $onWhatIsLeft, fee: $fee);
}

function plannedDue(int $left, ?string $on): Debt
{
    return new Debt('borrowed', ['type' => 'due', 'id' => 'due'], 'Loan', 'EGP', $left, payments: $on === null ? [] : [['left' => $left, 'interest' => 0, 'on' => $on]]);
}

function payoff(array $debts, ?int $extra): array
{
    return array_map(fn (array $of): array => [$of['ends'], $of['interest']], Payoff::of($debts, '2027-01-12', $extra));
}

it('comes to the numbers of the screen', function () {
    // 8,400 at 3%, of which the month that is over costs 252 already, paid with 5% or at least 400, and 1,500 more.
    $debts = [plannedCard(840000 + 25200), plannedDue(500000, '2027-05-20'), plannedParts(200000, 9)];
    [$card, $hany, $fridge] = payoff($debts, 150000);
    expect([$card[0], $hany[0]])->toBe([4, 4])
        ->and(intdiv($card[1] + 25200, 100))->toBe(746)
        // The screen pays the fridge until September. What the card frees goes to it: 386.15 in May, 1,900 in June and in July, and then nothing of its 18,000 is left.
        ->and($fridge)->toBe([6, 0])
        ->and(payoff($debts, null))->toBe([[33, $least = payoff([$debts[0]], null)[0][1]], [4, 0], [8, 0]])
        ->and((int) round(($least + 25200) / 100))->toBe(4937);
});

it('pays a card and then the next one, worked out by hand', function () {
    // The card: 1,000 at 2%, at least 100. Instalments: three of 300.
    $card = plannedCard(100000, '2', 10000);
    // January: 100 and 400 more: 500 left, 10.00 of interest. February: 100 and 400: 10 left, 0.20. March: 10.20.
    expect(payoff([$card], 40000))->toBe([[2, 1020]])
        // The instalments go on beside it, and nothing is left over for them before the last one.
        ->and(payoff([$card, plannedParts(30000, 3)], 40000))->toBe([[2, 1020], [2, 0]])
        // The smallest first. January: 300 and 400 on the instalments, 100 on the card: 900 left, 18.00 of interest. February: the last 200 of the instalments, 100 and 400 on the card: 418, 8.36.
        // March: 100, 400 and the 300 of the instalments: done.
        ->and(payoff([plannedParts(30000, 3), $card], 40000))->toBe([[1, 0], [2, 1800 + 836]])
        // Nothing extra, but what the instalments free: the card gets 100 for three months, and 400 from April on.
        ->and(payoff([plannedParts(30000, 3), $card], 0))->toBe([[2, 0], [4, 1800 + 1636 + 1469 + 698]])
        ->and(payoff([plannedParts(30000, 3), $card], null)[1][0])->toBe(11);
});

it('begins with the statement that is there', function () {
    // 1,000 on the statement with a least of 50, of which 20 are paid; 300 were bought since and have no interest yet.
    $card = plannedCard(128000, '2', 5000, paid: 2000, since: 30000);
    // 30 are paid: 950 of the statement are left, and 2% of them are 19.00.
    expect(Payoff::of([$card], '2027-01-12', 0)[0]['interest'])->toBe(payoff([plannedCard(128000 - 3000 + 1900, '2', 5000, from: '2027-02-05')], 0)[0][1] + 1900)
        // Until the next day to pay comes nothing is asked for, and there is no interest.
        ->and(payoff([plannedCard(5000, '2', 5000, from: '2027-04-05')], 0))->toBe([[3, 0]]);
});

it('pays a flat loan early only when all of it can be paid, and lowers the interest of the other kind with every pound', function () {
    // 1,200 in 12 payments of 100 with 10 of interest each. 100 more a month: after six months nothing is left.
    $flat = plannedParts(10000, 12, interest: 1000, kind: 'loan');
    expect(payoff([$flat], 10000))->toBe([[5, 6000]])->and(payoff([$flat], null))->toBe([[11, 12000]]);

    // 1,000 at 1% a month in three payments of 340.02, as LoanParts has them, and 300 more.
    $loan = new Debt('loan', ['type' => 'scheduled_item', 'id' => 'a'], 'Loan', 'EGP', 100000, monthly: 34002, onWhatIsLeft: true, payments: [
        ['left' => 100000, 'interest' => 1000, 'on' => '2027-01-15'], ['left' => 66998, 'interest' => 670, 'on' => '2027-02-15'], ['left' => 33666, 'interest' => 337, 'on' => '2027-03-15'],
    ]);
    // January: 330.02 and 300: 369.98 left. February: 3.70 of interest, 336.32 and 33.66 more: done.
    expect(payoff([$loan], 30000))->toBe([[1, 1000 + 370]])->and(payoff([$loan], null))->toBe([[2, 2007]])->and(payoff([$loan], 0))->toBe([[2, 2007]]);
});

it('takes the fee of the bank in any case, and late payments now', function () {
    expect(payoff([plannedParts(10000, 3, fee: 900)], 30000))->toBe([[0, 900]])
        ->and(payoff([plannedParts(10000, 3, first: '2026-11-15')], null))->toBe([[0, 0]]);
});

it('says when something never ends', function () {
    // 3% of interest against 2%; the 60 of now do not cover it either.
    $card = plannedCard(300000, '3', 6000, percent: '2');
    expect(payoff([$card], 0)[0][0])->toBeNull()
        ->and(payoff([$card], 100000)[0][0])->toBe(2)
        // Nobody agreed on a day, so it waits for what the other one frees.
        ->and(payoff([plannedDue(50000, null)], 0))->toBe([[null, 0]])
        ->and(payoff([plannedDue(50000, null), plannedParts(30000, 2)], 0))->toBe([[3, 0], [1, 0]])
        ->and(payoff([plannedDue(50000, '2100-01-01')], 0))->toBe([[null, 0]])
        ->and(payoff([], 0))->toBe([]);
});
