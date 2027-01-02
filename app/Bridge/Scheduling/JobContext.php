<?php

namespace App\Bridge\Scheduling;

use App\Models\ScheduledJob;
use Illuminate\Support\Carbon;

/**
 * Everything a {@see JobHandler} is given about the instance it is running for
 * (card#8425 / DL-325).
 *
 * ⛔ IT CARRIES THE INSTANCE'S DATA, NEVER THE MODEL. A handler holding the Eloquent row
 * could save it, and the scheduler's bookkeeping (`last_status`, `next_due_at`,
 * `consecutive_failures`) would then be written by two authors with no ordering between
 * them — a handler that saved after throwing would stamp a success it did not have. One
 * writer: {@see JobScheduler}.
 */
final class JobContext
{
    public function __construct(
        /** The instance name — the same handle `bridge:jobs` prints and callers remove by. */
        public readonly string $name,
        /** @var array<mixed> Handler input as stored on the row; `[]` when the row has none. */
        public readonly array $payload,
        /** When this instance ran before the current run, or null if this is its first. A failed or refused run counts. */
        public readonly ?Carbon $lastRunAt,
        /** The instance's configured cadence, in seconds. */
        public readonly int $intervalS,
        /** Which ingress drove this pass. Informational — never a permission axis. */
        public readonly JobPassSource $source,
    ) {}

    /**
     * @param  ?Carbon  $previousRunAt  passed in because {@see JobScheduler} stamps the row's
     *                                  `last_run_at` with the current run before the handler is called
     */
    public static function forJob(ScheduledJob $job, JobPassSource $source, ?Carbon $previousRunAt): self
    {
        return new self(
            name: $job->name,
            payload: $job->payload ?? [],
            lastRunAt: $previousRunAt,
            intervalS: $job->interval_s,
            source: $source,
        );
    }
}
