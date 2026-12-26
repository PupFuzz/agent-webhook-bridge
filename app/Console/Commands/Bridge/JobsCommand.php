<?php

namespace App\Console\Commands\Bridge;

use App\Bridge\Scheduling\JobPassSource;
use App\Bridge\Scheduling\JobRegistry;
use App\Bridge\Scheduling\JobScheduler;
use App\Bridge\Scheduling\JobSpec;
use App\Bridge\Scheduling\JobSpecException;
use App\Bridge\Scheduling\TickAdoptionNotice;
use App\Bridge\Scheduling\TickAssertRecord;
use App\Bridge\Scheduling\TickRecord;
use App\Bridge\Support\ProcessIdentity;
use App\Models\ScheduledJob;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * THE AUDIT SURFACE for the periodic-job registry (card#8425 / DL-325), and the operator's
 * hand-entry to the same runtime insert/remove API any code path uses.
 *
 * ⭐ *"GET the job list and you have named the entire periodic population of this install"*
 * — which no sweep across N crontabs on N accounts could give. That claim is only worth
 * anything if the listing filters NOTHING, so it prints disabled instances, refused
 * instances and instances whose handler no longer exists, each said out loud.
 *
 * ⭐ IT LEADS WITH THE JUSTIFICATIONS, not with the schedule. The operator's standing rule
 * is that a periodic job is the LAST resort and an agent must look for a non-cron answer
 * first; a listing that showed only names and intervals would answer *"what runs?"* and
 * leave *"why is any of this periodic?"* to archaeology. Every row prints the sentence its
 * inserter had to write, so a population that grew for bad reasons is visible at a glance.
 *
 *   bridge:jobs                          list every instance + the tick posture
 *   bridge:jobs --json                   the same, machine-readable (session-start hooks)
 *   bridge:jobs --assert-tick            exit non-zero if a DECLARED tick is not fresh
 *   bridge:jobs add <name> --handler= --interval= --owner= --docs-ref= --justification=
 *   bridge:jobs remove|enable|disable <name>
 *   bridge:jobs run                      one pass now (an operator asking, not a clock)
 *   bridge:jobs install-tick             add this install's `bridge:tick` line to the crontab, after a yes
 *
 * ⭐ `--assert-tick` IS ALSO THE WRITE SITE for {@see TickAssertRecord}
 * (card#8425 / DL-351): this command is where the tick horizon is READ, so it is the only
 * place the bridge can observe that anything reads it. Without that record a declared horizon
 * with no hook behind it is indistinguishable from an install that declared nothing, while
 * reading as coverage to whoever audits the config.
 *
 * ⚑ `add` IS AN UPSERT and refuses loudly: an unknown handler, a state-mutating handler
 * this install has disarmed, or a missing justification all throw rather than storing a
 * row that could never run. `App\Bridge\Scheduling\JobSpec` owns those rules — this command
 * only parses options, so a hand-added job and a programmatically-inserted one cannot
 * diverge.
 */
class JobsCommand extends BridgeCommand
{
    /** Every action {@see handleGuarded} runs — the one list `--help` and the unknown-action error print. */
    private const ACTIONS = 'list|add|remove|enable|disable|run|install-tick';

    protected $signature = 'bridge:jobs '
        .'{action=list : '.self::ACTIONS.'} '
        .'{name? : the instance name, for add/remove/enable/disable} '
        .'{--handler= : the registered handler an added instance invokes} '
        .'{--interval= : seconds between passes} '
        .'{--owner= : who is answerable for this job} '
        .'{--docs-ref= : where this job is documented} '
        .'{--justification= : REQUIRED on add — one sentence on why this cannot be event-driven} '
        .'{--payload= : JSON handler input} '
        .'{--json : machine-readable output} '
        .'{--assert-tick : list only — exit non-zero when a DECLARED tick is not fresh} '
        .'{--yes : install-tick only — skip the confirmation prompt (the prompt IS the gate; pass this only in a runbook you own)}';

    protected $description = 'Enumerate and edit the periodic-job registry; report tick freshness';

    public function __construct(
        private readonly JobRegistry $registry,
        private readonly JobScheduler $scheduler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        return $this->guardDatabase($this->handleGuarded(...), $this->stderr());
    }

    /**
     * Offer this install's own `bridge:tick` crontab line and, on an explicit yes, install it
     * (card#9099).
     *
     * ⛔ THE ORDER OF THE TWO WRITES IS THE WHOLE DESIGN, and it is canon #14's
     * refusable-part-first rule on a two-part mutation. Adoption is TWO independent things: the
     * crontab LINE (the clock) and the declared HORIZON (`BRIDGE_JOBS_TICK_EXPECTED_EVERY`,
     * which is what {@see TickPosture} actually reads). Declaring the horizon while no line runs
     * produces `adopted` + never-asserted — a LIVE FALSE ALARM on an install with no clock. The
     * inverse leaves `TickState::Undeclared`: the line runs, the alarm is not armed, which is
     * benign and which `TickAdoptionNotice::alreadyTicking()` already reports. So the line goes
     * FIRST and the horizon SECOND, and any refusal or failure of the second half lands in the
     * benign state rather than the alarming one.
     *
     * ⚑ IT REFUSES RATHER THAN GUESSES, in four places: as root (the line belongs in the
     * seat-owner account's own crontab, never root's — the notice has said so since DL-361);
     * with interaction switched off and no `--yes` (the confirmation IS the gate); when the
     * base path cannot be rendered into a line that runs; and when a `bridge:tick` line is already present, because a second line loses the
     * shared pass lock and skips.
     *
     * ⚠ THE CONFIRMATION GUARD TESTS `isInteractive()`, NOT A TERMINAL: a PIPED answer
     * confirms and writes the line with no human present, and a held-open silent stdin blocks
     * at the prompt. Both are ACCEPTED by operator
     * decision (card#9255, 2026-09-13 — automating the crontab install is acceptable), which is
     * why this guard is not on `BridgeCommand::canPromptToConfirm()`. The refusal names
     * `--no-interaction` alone although the quieting options clear `isInteractive()` too:
     * they also silence the refusal line, so a run that prints it passed `--no-interaction`.
     */
    private function installTick(): int
    {
        $notice = TickAdoptionNotice::forThisInstall();

        if ($this->laravel->make(ProcessIdentity::class)->euid() === 0) {
            $this->stderr()->writeln('bridge:jobs install-tick: REFUSED as root. The tick line belongs in the '
                ."seat-owner account's OWN crontab, never root's — a root tick runs every job as root. Re-run as the "
                .'account that owns this checkout.');

            return self::FAILURE;
        }

        $line = $notice->crontabLine();
        if ($line === null) {
            $this->stderr()->writeln('bridge:jobs install-tick: this install\'s base path does not render into a '
                .'crontab line that would run (a space or a shell metacharacter in the path). Nothing was changed.');

            return self::FAILURE;
        }

        $existing = $this->readCrontab();
        if ($existing === null) {
            $this->stderr()->writeln('bridge:jobs install-tick: could not read this account\'s crontab (`crontab -l`). '
                .'Nothing was changed — a crontab this command cannot read is one it must not overwrite.');

            return self::FAILURE;
        }

        if (str_contains($existing, 'bridge:tick')) {
            $this->line('bridge:jobs install-tick: a `bridge:tick` line is ALREADY in this account\'s crontab. '
                .'Nothing was changed — ONE LINE PER INSTALL, and a second would lose the shared pass lock and skip.');
            $this->line('  If the bridge still reports no tick, the LINE is not the problem: `php artisan bridge:jobs` '
                .'shows what the bridge can see, and a cleared cache store loses the record without stopping the line.');

            return self::SUCCESS;
        }

        $this->line('This install has adopted no tick. The line below would be added to THIS account\'s crontab:');
        $this->line('');
        $this->line('  '.$line);
        $this->line('');

        if (! $notice->interpreterIsNamed()) {
            $this->line('⚠ The interpreter could not be named absolutely, so the line falls back to a bare `php` — '
                .'which is an assumption about cron\'s minimal PATH, not a fact about it. Check it runs.');
        }

        if (! $this->option('yes')) {
            if (! $this->input->isInteractive()) {
                $this->stderr()->writeln('bridge:jobs install-tick: REFUSED — interaction is switched off for this run '
                    .'(`--no-interaction`/`-n`), so there is no prompt to confirm at, and `--yes` was not passed. '
                    .'The confirmation IS the gate; this command does not mutate a crontab unasked. '
                    .'Re-run without `-n` to be asked, or pass `--yes` to install the line without asking.');

                return self::FAILURE;
            }

            if (! $this->confirm('Install this line into your crontab now?', false)) {
                $this->line('Nothing was changed.');

                return self::SUCCESS;
            }
        }

        if (! $this->writeCrontab(rtrim($existing, "\n")."\n".$line."\n")) {
            $this->stderr()->writeln('bridge:jobs install-tick: `crontab -` refused the new table. Nothing was changed.');

            return self::FAILURE;
        }

        $this->line('✓ crontab line installed.');

        // SECOND, and only now: the alarm. Everything below can fail or be declined and this
        // install is still strictly better off than it started — the clock runs.
        $this->line('');
        $this->line('The clock now runs. What is NOT yet armed is the ALARM that tells you when it stops: '
            .'declare the horizon so a dead line goes LOUD instead of sitting silent.');
        $this->line('  BRIDGE_JOBS_TICK_EXPECTED_EVERY='.TickAdoptionNotice::horizonS().'   (in .env)');
        $this->line('  ⚠ a .env edit is INERT under `php artisan config:cache` until the cache is rebuilt.');
        $this->line('  Then wire something that ASKS: `php artisan bridge:jobs --assert-tick`, from a session-start '
            .'hook or any periodic runbook step. A declared horizon nothing ever reads is a dead alarm that reads '
            .'as coverage.');

        return self::SUCCESS;
    }

    /** This account's crontab text, '' when it has none, or null when it could not be read. */
    private function readCrontab(): ?string
    {
        $proc = new Process(['crontab', '-l']);
        $proc->run();

        if ($proc->isSuccessful()) {
            return $proc->getOutput();
        }

        // `crontab -l` exits non-zero with "no crontab for <user>" when the account simply has
        // none — an EMPTY table, not an unreadable one, and the two take opposite actions.
        return str_contains(strtolower($proc->getErrorOutput()), 'no crontab for') ? '' : null;
    }

    private function writeCrontab(string $table): bool
    {
        $proc = new Process(['crontab', '-'], null, null, $table);
        $proc->run();

        return $proc->isSuccessful();
    }

    private function handleGuarded(): int
    {
        return match ((string) $this->argument('action')) {
            'list' => $this->list(),
            'add' => $this->add(),
            'remove' => $this->mutate('remove'),
            'enable' => $this->mutate('enable'),
            'disable' => $this->mutate('disable'),
            'run' => $this->runPassNow(),
            'install-tick' => $this->installTick(),
            default => $this->unknownAction(),
        };
    }

    private function unknownAction(): int
    {
        $this->error("unknown action '".(string) $this->argument('action')."' — one of: ".str_replace('|', ', ', self::ACTIONS));

        return self::FAILURE;
    }

    private function list(): int
    {
        // ⭐ THE ASSERTION RECORDS THAT IT WAS ASKED, BEFORE IT ANSWERS (card#8425 / DL-351).
        // A declared horizon nothing ever asserts is a dead alarm that reads as coverage, and
        // this entry point is the only place that fact is observable — `bridge:check` reports
        // it and deliberately does not write it, or the preflight would extinguish its own
        // warn on first run. The fact recorded is that the assert RAN, never that it passed:
        // a hook that fires and reds is a watched install, which is the whole point.
        if ($this->option('assert-tick')) {
            TickAssertRecord::stamp();
        }

        $posture = TickRecord::posture();
        $jobs = $this->registry->all();

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'tick' => $posture->toArray(),
                'jobs' => $jobs->map(fn (ScheduledJob $j): array => $this->rowToArray($j))->all(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line($posture->summary());
            $this->newLine();

            if ($jobs->isEmpty()) {
                // NOT an error and NOT a warning. An empty registry is the correct state of
                // an install that found an event-driven answer for everything — which is
                // what this design asks an agent to try first.
                $this->line('registry: EMPTY — this install runs no periodic jobs.');
            }

            foreach ($jobs as $job) {
                $this->line($this->describe($job));
            }
        }

        // ⭐ The assertion is a FLAG on the enumeration rather than its own command: a hook
        // that asserts should be able to print what it asserted on when it fires, and two
        // commands would let the two answers be taken a minute apart.
        //
        // ⛔ THE REASON GOES TO STDERR, NEVER STDOUT, and this is not a style choice. Under
        // `--json` stdout carries ONE document that a hook parses; `$this->error()` writes
        // to stdout, so it would append a human sentence to that document and the hook
        // would fail to decode it at exactly the moment the alarm fired — the alarm
        // breaking its own consumer. Stderr is where a message that is not the answer goes
        // (the same rule `bridge:sign` follows for its diagnostics, DL-322).
        if ($this->option('assert-tick') && $posture->failsAssertion()) {
            $this->stderr()->writeln('<error>'.$posture->summary().'</error>');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * The stream a message that is NOT the answer goes to.
     *
     * ⚑ THE FALLBACK ARM IS REACHABLE, not a guard against an impossible state: a console
     * invocation gets a `ConsoleOutputInterface` with a separate error stream, and
     * `Artisan::call()` / the suite pass a plain buffer that has none. Where there is no
     * second stream there is also no document to protect, so writing to the one stream is
     * the right answer there rather than a degraded one.
     */
    private function stderr(): OutputInterface
    {
        $output = $this->output->getOutput();

        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }

    /**
     * ⛔ EVERY STORED COLUMN IS PRINTED HERE, AND THAT IS THE CONTRACT — not a courtesy and
     * not a formatting preference. `App\Models\ScheduledJob` states the no-secrets rule over
     * the whole STORE, and that rule is only honest while the enumeration prints what the
     * store holds: a column this method omits is a place a value can sit unread on the one
     * surface an operator audits. The claim was maintained by hand and was false twice
     * (`payload` and `last_duration_ms`; then `next_due_at` and a conditional
     * `last_summary`), so it is now held by a test that reads the column list off the SCHEMA
     * — `Tests\Feature\Console\JobsCommandOutputTest` — rather than by care.
     *
     * ⚑ `--json` PRINTS THE SAME POPULATION, and the two surfaces are separately guarded:
     * {@see self::rowToArray()} is the machine half, this is the human half, and a column
     * reaching only one of them is the defect the guard exists to red.
     */
    private function describe(ScheduledJob $job): string
    {
        $head = sprintf(
            '%s%s  handler=%s  every=%ds  owner=%s  docs=%s',
            $job->enabled ? '' : '[disabled] ',
            (string) $job->name,
            (string) $job->handler,
            (int) $job->interval_s,
            (string) $job->owner,
            (string) $job->docs_ref,
        );

        // ⚑ `last_summary` IS PRINTED ON EVERY OUTCOME, not only on `ok`. It carries the
        // handler's own account of a good pass, the EXCEPTION CLASS of a failed one and the
        // refusal REASON of a refused one — three different facts, and the two that were
        // dropped are the two an operator reading this listing is there to find. Each
        // remaining part is keyed on ITS OWN value rather than on the status, so a row
        // cannot lose a stored value to a branch it does not sit on.
        $last = $job->last_status === null
            ? '    last: never run'
            : sprintf(
                '    last: %s at %s%s — %s%s%s',
                strtoupper((string) $job->last_status),
                $job->last_run_at?->toIso8601String() ?? '?',
                $job->last_duration_ms === null ? '' : ' in '.(int) $job->last_duration_ms.'ms',
                (string) $job->last_summary,
                $job->last_error === null ? '' : ' — '.(string) $job->last_error,
                (int) $job->consecutive_failures > 0 ? ' ('.(int) $job->consecutive_failures.' consecutive)' : '',
            );

        // ⚑ WHEN IT RUNS NEXT is the other half of "when", and the half a reader asking
        // "is this thing still going to happen?" needs. NULL is not unknown: the column's
        // stored meaning is "never run, due now" (both drivers sort NULL first on ASC, so a
        // fresh row wins the oldest-first ordering), so it is printed as that rather than
        // as a blank that reads like a missing value.
        $next = '    next due: '.($job->next_due_at?->toIso8601String() ?? 'now (never run)');

        // ⭐ `payload` IS PRINTED, and its absence would have falsified this command's own
        // headline claim. "GET the job list and you have named the entire periodic
        // population" is a claim about what each row DOES, and the payload is the handler's
        // input — a row whose input is invisible is a job whose behaviour the audit cannot
        // see. It is also the column the no-secrets rule is stated over: the rule is only
        // honest while the value is in fact operator-visible.
        $payload = $job->payload === null || $job->payload === []
            ? ''
            : "\n    payload: ".(string) json_encode($job->payload, JSON_UNESCAPED_SLASHES);

        // Last, and on its own line, because it is the line a reader auditing the
        // population is actually there to read.
        return $head."\n".$last."\n".$next.$payload."\n    why periodic: ".(string) $job->justification."\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function rowToArray(ScheduledJob $job): array
    {
        return [
            'name' => (string) $job->name,
            'handler' => (string) $job->handler,
            'interval_s' => (int) $job->interval_s,
            'owner' => (string) $job->owner,
            'docs_ref' => (string) $job->docs_ref,
            'justification' => (string) $job->justification,
            'enabled' => (bool) $job->enabled,
            'last_status' => $job->last_status,
            'last_run_at' => $job->last_run_at?->toIso8601String(),
            'next_due_at' => $job->next_due_at?->toIso8601String(),
            'last_summary' => $job->last_summary,
            'last_error' => $job->last_error,
            'last_duration_ms' => $job->last_duration_ms,
            'payload' => $job->payload,
            'consecutive_failures' => (int) $job->consecutive_failures,
        ];
    }

    private function add(): int
    {
        $name = $this->argument('name');
        if (! is_string($name) || $name === '') {
            $this->error('bridge:jobs add needs a name');

            return self::FAILURE;
        }

        $payload = [];
        $rawPayload = $this->strOption('payload');
        if ($rawPayload !== null) {
            $decoded = json_decode($rawPayload, true);
            if (! is_array($decoded)) {
                $this->error('--payload must be a JSON object or array');

                return self::FAILURE;
            }
            $payload = $decoded;
        }

        try {
            $spec = new JobSpec(
                name: $name,
                handler: (string) $this->strOption('handler'),
                intervalS: (int) $this->strOption('interval'),
                owner: (string) $this->strOption('owner'),
                docsRef: (string) $this->strOption('docs-ref'),
                justification: (string) $this->strOption('justification'),
                payload: $payload,
            );
            $this->registry->insert($spec);
        } catch (JobSpecException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("declared '{$name}'.");

        return self::SUCCESS;
    }

    private function mutate(string $action): int
    {
        $name = $this->argument('name');
        if (! is_string($name) || $name === '') {
            $this->error("bridge:jobs {$action} needs a name");

            return self::FAILURE;
        }

        $found = match ($action) {
            'remove' => $this->registry->remove($name),
            'enable' => $this->registry->setEnabled($name, true),
            default => $this->registry->setEnabled($name, false),
        };

        if (! $found) {
            $this->error("no job named '{$name}' in the registry");

            return self::FAILURE;
        }

        $this->info("{$action}d '{$name}'.");

        return self::SUCCESS;
    }

    /**
     * ⚑ IT EXITS NON-ZERO ON A PASS FAULT, exactly as `bridge:tick` does and for the same
     * reason: an operator (or a script) asking for a pass and getting exit 0 has been told
     * the registry is fine when nothing ran. An ORDINARY skip — the lock, the interval, a
     * disabled registry — is still 0; those are answers, not faults.
     */
    private function runPassNow(): int
    {
        $result = $this->scheduler->passSafely(JobPassSource::Manual);
        $this->line($result->summary());

        return $result->passFailed() ? self::FAILURE : self::SUCCESS;
    }
}
