<?php

namespace App\Bridge\Scheduling;

use App\Bridge\Support\RedactedErrorText;
use App\Models\ScheduledJob;
use Throwable;

/**
 * Why a declared sweep job is NOT running on a clock on this install, naming the key, and the artisan
 * command that fixes it where one does — or null when nothing stands in the way (the instance exists,
 * is enabled, was not refused at its last run, and the registry runs jobs at all). Reading the registry
 * never throws: it is read on alert and check paths, so an unreadable answer is itself named.
 */
final class JobClockGap
{
    private function __construct(
        public readonly string $cause,
        public readonly ?string $command = null,
    ) {}

    public function sentence(): string
    {
        return $this->cause.($this->command === null ? '' : ' — '.$this->command);
    }

    /**
     * @param  string  $sweep  what the operator calls this job
     * @param  string  $jobsOff  what does not happen while no periodic job runs at all
     * @param  string  $noPass  what does not happen while the registry can run no pass
     */
    public static function of(JobSpec $spec, string $sweep, string $jobsOff, string $noPass): ?self
    {
        try {
            $posture = JobsConfig::fromConfig();
            if (! $posture->enabled) {
                return new self('BRIDGE_JOBS_ENABLED=false — no periodic job runs on this install, '.$jobsOff);
            }
            if ($posture->problem !== null) {
                return new self('the job registry can run no pass on this install, '.$noPass.': '.$posture->problem);
            }
            $job = ScheduledJob::query()->where('name', $spec->name)->first();
        } catch (Throwable $e) {
            return new self("whether {$sweep} can run could not be determined (".RedactedErrorText::of($e).')');
        }
        if ($job === null) {
            return new self("the periodic job `{$spec->name}` is not declared (docs/periodic-jobs.md)", $spec->addCommand());
        }
        if (! (bool) $job->enabled) {
            return new self("the periodic job `{$spec->name}` is disabled", "php artisan bridge:jobs enable {$spec->name}");
        }
        if ($job->last_status === ScheduledJob::STATUS_REFUSED) {
            return new self("the periodic job `{$spec->name}` was REFUSED at its last run: ".(string) $job->last_error);
        }

        return null;
    }
}
