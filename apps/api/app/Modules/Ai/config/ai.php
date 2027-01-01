<?php

// Merged by AiServiceProvider::register(), so `config:cache` keeps these values as it does those of
// config/*.php. The analyser only knows that folder. The key is in config/services.php (`anthropic.key`).

return [
    // Any current Claude model. A cheaper one costs less and understands less: see README.md.
    'model' => env('AI_MODEL', 'claude-opus-5-6'), // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig

    // How much the model thinks before it answers: low, medium, high, xhigh or max. Somebody is waiting.
    'effort' => env('AI_EFFORT', 'low'), // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig

    // The most one answer may be, thinking included.
    'max_tokens' => 8000,

    // Seconds for one call, and how often it is tried again after a failure that may pass.
    'timeout' => (int) env('AI_TIMEOUT', 40), // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
    'retries' => 1,

    // Raise it when what users agree to changes (who gets the data, or what is sent): everybody is asked again.
    // The apps hold the words: raise CLAUDE_TEXT_VERSION (web) and `claudeTextVersion` (phone) with it.
    // 2: credit cards and instalments, what one owns, cars, and zakat when asked.
    'consent_version' => 2,

    // US dollars for a million tokens, as [input, output, read from the cache]: for `ai_jobs.cost_micros`, an estimate to
    // watch the bill with. A model that is not here is recorded without a cost, and counts for the monthly limit at the dearest
    // prices here.
    'prices' => [
        'claude-opus-5-6' => [4.0, 20.0, 0.20],
        'claude-opus-5-5' => [4.0, 20.0, 0.20],
        'claude-sonnet-5-6' => [2.0, 10.0, 0.10],
        'claude-haiku-5-5' => [0.10, 0.50, 0.01],
    ],
];
