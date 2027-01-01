<?php

return [
    'loan_needs_approval' => 'This workspace wants an approval for this amount first, so the loan cannot be recorded this way.',
    'loan_transaction_hidden' => 'This money moved in an account you cannot see. Somebody who can see it has to cancel the loan.',
    'loan_is_recorded' => 'This loan is recorded with a transaction, so its contact, direction and currency stay as they are. Cancel the loan and record it again.',
    'loan_is_taken_back' => 'The transaction of this loan is cancelled, so the loan stays cancelled. Record it again if the money moved.',
    'loan_pays_nothing' => 'This transaction is the money of a loan, so it cannot pay another amount as well.',
    'due_of_loan' => 'This loan moved money in an account, so it is not deleted. Cancel the loan instead: that takes the money back too.',
    'transaction_of_loan' => 'This transaction belongs to a loan, so its amount, account, type and contact stay as they are. To take it back, cancel the loan.',
];
