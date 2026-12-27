<?php

return [
    'visibility_follows_account_workspace' => 'This account is shared, so everybody in the workspace sees what is recorded in it. Use a private account for a private transaction.',
    'visibility_follows_account_private' => 'This account is private, so everything recorded in it is private too.',
    'hides_from_others' => 'Only the person who recorded this can move it to a private account.',
    'transfer_side_hidden' => 'The other side of this transfer is in a private account of another member, so you cannot change it.',

    'transaction_is_void' => 'This transaction is void and cannot be changed any more.',
    'transaction_not_a_draft' => 'Only a draft can be deleted. Void this transaction instead: it leaves the balance and stays in the history.',
    'transaction_needs_approval' => 'This change needs an approval. Void the transaction and record it again the way it should be.',
    'transaction_unknown' => 'This transaction does not exist in this workspace.',
    'wrong_status_draft' => 'This is still a draft. Delete it instead.',
    'wrong_status_pending' => 'This transaction is waiting already.',
    'wrong_status_posted' => 'This transaction is posted already.',

    'amount_of_other_currency' => 'The amount must be in :currency, the currency of the account.',
    'amount_out_of_range' => 'Enter an amount above zero that is not too large.',
    'posted_in_the_future' => 'This day has not come yet. Save it as a draft, or choose today or an earlier day.',
    'line_unknown' => 'This line does not belong to the transaction.',
    'line_needs_amount' => 'Enter the amount of this line.',
    'lines_do_not_add_up' => 'The lines must add up to the whole amount.',
    'dimension_unavailable' => 'This field is not available.',

    'transfer_to_itself' => 'Choose two different accounts.',
    'received_needed' => 'The accounts have different currencies. Enter the amount that arrives.',
    'received_is_amount' => 'Both accounts have the same currency, so the same amount arrives.',
    'transfer_not_turned' => 'One account of this transfer is private and the other one is shared, so neither can move to the other side. Void the transfer and record it again.',
    'transfer_rate_impossible' => 'These two amounts cannot be the same money. Check them.',
    'rate_not_needed' => 'The account is in :currency, the base currency, so there is no rate.',
    'rate_from_amounts' => 'One of the accounts is in the base currency, so the two amounts are the rate.',
    'rate_of_other_currency' => 'The rate must be the price of one :currency or one :base.',

    'shared_template_with_private_account' => 'A shared template cannot use a private account.',

    'template_line_empty' => 'This line is empty. Enter a category or an amount, or remove it.',

    'bulk_refused' => 'Nothing was changed, because some of the transactions do not allow it.',
    'transfer_has_no_category' => 'A transfer has no category.',
    'transaction_is_split' => 'This transaction is split over several categories. Change it by itself.',
    'too_many_tags' => 'A transaction can have at most :max tags.',
];
