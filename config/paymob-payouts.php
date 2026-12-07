<?php

return [

    /*
    | Paymob Payouts credentials (from Paymob; separate from Accept / online payments).
    | Keep them in .env, never in code.
    */
    'client_id' => env('PAYMOB_PAYOUTS_CLIENT_ID'),
    'client_secret' => env('PAYMOB_PAYOUTS_CLIENT_SECRET'),
    'username' => env('PAYMOB_PAYOUTS_USERNAME'),
    'password' => env('PAYMOB_PAYOUTS_PASSWORD'),

    // 'staging' (test money) or 'production' (real money).
    'environment' => env('PAYMOB_PAYOUTS_ENV', 'staging'),

    // Override the host if Paymob gives you a different one.
    'base_url' => env('PAYMOB_PAYOUTS_BASE_URL'),

    // Seconds to wait for Paymob. A payout that times out is recorded as "unknown" and checked later.
    'timeout' => (int) env('PAYMOB_PAYOUTS_TIMEOUT', 60),
    'connect_timeout' => (int) env('PAYMOB_PAYOUTS_CONNECT_TIMEOUT', 10),

    // Cache store for the access token (null = default store). Use a shared store (redis, database, file).
    'cache_store' => env('PAYMOB_PAYOUTS_CACHE_STORE'),

    // Log channel for payout activity (null = default channel).
    'log_channel' => env('PAYMOB_PAYOUTS_LOG_CHANNEL'),

    // Table that records every payout (PayoutManager).
    'table' => 'paymob_payouts',

    // Reconcile: payouts still pending / unknown after this many minutes are checked with Paymob.
    'reconcile_after_minutes' => 2,

    // Reconcile: an "unknown" payout Paymob still cannot find is checked less often as its checks add
    // up (it is never marked failed automatically). Checks so far => minutes between checks.
    // With the defaults and a 5-minute schedule: every run for about 30 minutes, then every 30
    // minutes, then every 2 hours, then every 6 hours. [] checks it on every run.
    'reconcile_backoff' => [6 => 30, 12 => 120, 24 => 360],

    // Alert: fire the PayoutStuck event (once per payout) when a payout has been "unknown" this
    // many minutes and Paymob still cannot confirm it. Listen to it to notify someone. null = off.
    'stuck_after_minutes' => 60,
];
