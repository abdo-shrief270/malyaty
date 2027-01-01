<?php

return [
    'limit_near' => [
        'subject' => 'Claude is close to its monthly limit',
        'intro' => 'Claude has cost about $:spent this month. The limit you set for :app is $:limit.',
        'action' => 'See the cost',
        'outro' => 'At the limit Claude stops answering everybody until next month. You can raise the limit in the admin panel.',
    ],
    'limit_reached' => [
        'subject' => 'Claude reached its monthly limit and stopped',
        'intro' => 'Claude has cost about $:spent this month, and the limit you set for :app is $:limit. It answers nobody until next month.',
        'action' => 'See the cost',
        'outro' => 'Raise the limit in the admin panel and Claude answers again at once.',
    ],
];
