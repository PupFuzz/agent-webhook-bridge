<?php

namespace App\Bridge\Check;

/** The fix every check prints for a table of the bridge's own database that it could not read. */
final class LedgerRemedy
{
    /** `--force`, as the update runbook has it: without it a production install asks, and a run with no terminal is cancelled. */
    public static function migrate(string $table): string
    {
        return "if this install has not run `php artisan migrate --force` since the upgrade that added {$table}, run it, then re-run bridge:check";
    }
}
