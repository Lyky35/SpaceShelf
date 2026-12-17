<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Inactive Account Purge
    |--------------------------------------------------------------------------
    |
    | Non-admin accounts with no login activity for this many days are
    | permanently deleted by the daily spaceshelf:scheduler:purge-inactive-accounts
    | command. Accounts that never logged in are measured from their
    | registration date. Bot accounts are exempt — they follow their own
    | lifecycle (bots.population.deletion_after_days via BotPopulation).
    |
    */

    'inactive_delete_days' => env('ACCOUNTS_INACTIVE_DELETE_DAYS', 35),
];
