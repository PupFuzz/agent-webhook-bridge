<?php

namespace App\Console\Commands\Bridge;

use App\Bridge\Console\WritesTextVerbatim;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\SubscriptionRegistry;
use App\Bridge\Support\TerminalProbe;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Base for the bridge:* commands. Holds small shared helpers so each command
 * doesn't re-implement them: the "non-empty string option or null" coercion
 * (e.g. --agent), the error stream and the DB-failure guard.
 */
abstract class BridgeCommand extends Command
{
    use WritesTextVerbatim;

    /**
     * WILL A HUMAN SEE THIS QUESTION, AND CAN THEY ANSWER IT? That one sentence is the whole
     * of what this predicate decides, and it is what every `bridge:*` command that gates a
     * mutation behind a confirmation must ask before it prepares one. It is not "is there a
     * tty", not "is interaction enabled", and not "is there a keyboard" — each of those is one
     * necessary condition, each has been SHIPPED ALONE IN THIS REPO AS THE WHOLE GATE, and
     * each was then falsified by measurement:
     *
     *  - `isInteractive()` ALONE is not a human. Under a PIPE it stays true and
     *    `QuestionHelper` goes on to read stdin — `printf 'yes\n' |` answered for nobody and
     *    WROTE, and a pipe that never writes blocked the command.
     *  - {@see TerminalProbe::hasKeyboard()} ALONE is not consent. Under `-n` AT A TERMINAL a
     *    keyboard is present and the operator has still said do not interact — a gate reading
     *    only the probe prepared an offer and made bearer-authenticated API calls before
     *    `confirm()` silently took the NO default, and under `-q` it did that with a silent console.
     *  - Both of those together are still only "an answer CAN COME BACK". They say nothing
     *    about whether the question ARRIVES. `Illuminate\Console\OutputStyle` does not
     *    implement `ConsoleOutputInterface`, so `QuestionHelper::ask`'s `getErrorOutput()`
     *    diversion never fires and the question is written to STDOUT (measured, with a raw
     *    `ConsoleOutput` as the positive control that DOES divert to stderr). So under
     *    `php artisan bridge:provision | tee setup.log` at a terminal the gate passed, the
     *    request was made, the question landed in the log file, and the command blocked on the
     *    tty with nothing on screen — indistinguishable from a hang.
     *
     * ⚑ WHY THE INTERACTIVITY TERM IS NOT SPELLED OUT AS A FLAG LIST. `Application::configureIO`
     * clears `isInteractive()` for `--no-interaction`/`-n` AND for any negative shell verbosity
     * — `-q`, `--silent`, or an inherited `SHELL_VERBOSITY<0`. An enumeration of those flags is
     * a restatement, and every DOC restatement this repo has written has drifted from it — the
     * two this card shipped were already narrower than the predicate on the day they were
     * written, each inside the same sentence that claimed not to re-enumerate. So there are
     * exactly TWO copies of the flag list left and both are accounted for: THIS one, which
     * owns the rule, and the operator-facing fallback message in
     * `App\Bridge\Provision\WritebackIdentityOffer`. That second copy is load-bearing —
     * an operator reading a console line cannot follow a `{@see}` — so DELETE-and-point is
     * not available for it and it is GUARDED instead: `Tests\Unit\Docs\InteractivityFlagListGuardTest`
     * re-derives the flag set from `Application::configureIO` ITSELF and reds both on a copy
     * that drops a condition and on a THIRD copy appearing anywhere in the tree. Every other
     * surface states the PROPERTY and points HERE — this run may ask only where a human is at
     * a terminal on both ends and has not said otherwise.
     *
     * ⚠ `bridge:jobs install-tick` HAS a second copy — same class, guarded by an
     * `isInteractive()` test alone (measured live: a piped `yes` installs a
     * crontab line with no human present; a held pipe blocks). It is deliberately NOT on
     * this predicate, and that is a DECISION, not pending work: moving it would change what
     * an already-shipped command refuses, the operator was asked, and the operator DECLINED
     * the migration (**card#9255**, 2026-09-13 — automating the crontab install is
     * acceptable). So a piped confirmation to `install-tick` is ACCEPTED behaviour, and the
     * held-pipe hang was accepted with it. ⚠ Should a later decision migrate it after all,
     * that is the point at which the screen half's measurement seam starts to matter —
     * `App\Bridge\Support\SystemTerminalProbe` owns why fd 1 and `$this->output` can diverge
     * and what to do about it then.
     */
    protected function canPromptToConfirm(): bool
    {
        $terminal = $this->laravel->make(TerminalProbe::class);

        return $this->input->isInteractive()
            && $terminal->hasKeyboard()
            && $terminal->hasScreen();
    }

    /**
     * A console option coerced to a non-empty string, or null when absent/blank.
     */
    protected function strOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The agents a command works on: the one `--agent` names, or all of them. Null, with the
     * error already printed, when `--agent` names no agent config.
     *
     * @return ?list<AgentConfig>
     */
    protected function selectedAgents(SubscriptionRegistry $registry): ?array
    {
        $all = $registry->agentConfigs();
        $only = $this->strOption('agent');
        if ($only === null) {
            return $all;
        }

        $named = array_values(array_filter($all, static fn (AgentConfig $a): bool => $a->agentName === $only));
        if ($named === []) {
            $this->error("no agent config named '{$only}' in ".config('bridge.config_dir'));

            return null;
        }

        return $named;
    }

    /**
     * The stream a message that is NOT the answer goes to, for a command whose stdout is a machine
     * channel: `$this->error()` writes to STDOUT, where the message would land inside the document or
     * the `$(…)` capture the caller reads. `Artisan::call()` and the suite pass a plain buffer with no
     * separate error stream, and the message then goes to that one output.
     */
    protected function errorStream(): OutputInterface
    {
        $output = $this->output->getOutput();

        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }

    /**
     * Run a DB-touching command body, turning an unreachable/misconfigured
     * database into a clear one-line message + FAILURE rather than an uncaught
     * QueryException stack trace (the exit code is non-zero either way). Mirrors
     * CheckCommand's clean "database: …" handling for the read/maintenance
     * commands. Non-DB exceptions propagate unchanged.
     *
     * ⛔ THE CAUSE IS MEASURED, NOT ASSUMED. Every `QueryException` used to be reported as
     * *"database unreachable — check DB_HOST / DB_DATABASE / credentials"*, which sends an
     * operator to the one place that is demonstrably fine whenever the server answered and
     * the SCHEMA is what is wrong — the reachable case, and the one an install that upgraded
     * without running `php artisan migrate` lands in. A wrong-but-specific cause is worse
     * than an honest generic one, so the branch is decided by asking the server, not by
     * pattern-matching a driver-specific message (`no such table` is `HY000` on SQLite and
     * `42S02` on MariaDB — a sniff would have been right on one CI leg and wrong on the other).
     *
     * ⚑ `$diagnostics` EXISTS FOR THE COMMANDS THAT OWN A STDOUT DOCUMENT. `$this->error()`
     * writes to STDOUT, which is correct for a command whose stdout is prose and wrong for
     * one whose stdout is a single JSON document a hook parses — there, this message would
     * append a human sentence to the document and the consumer would fail to decode it at
     * exactly the moment the fault fired. Such a caller passes its own error stream; the
     * message text is the same either way, so the two cannot drift.
     *
     * @param  \Closure(): int  $body
     */
    protected function guardDatabase(\Closure $body, ?OutputInterface $diagnostics = null): int
    {
        try {
            return $body();
        } catch (QueryException|PDOException $e) {
            // A connection that cannot be OPENED surfaces as a bare PDOException wherever the first
            // statement is a transaction begin (`DB::transaction()` connects before any query runs),
            // so it never becomes a QueryException and would otherwise escape as a stack trace.
            $connection = $e instanceof QueryException ? $e->getConnectionName() : DB::getDefaultConnection();
            $message = $this->databaseAnswers($connection)
                ? 'database query failed, but the server ANSWERED — this is not connectivity. An install '
                    .'that has not run `php artisan migrate` is the usual cause ('.$e->getMessage().')'
                : 'database unreachable — check DB_HOST / DB_DATABASE / credentials in .env ('.$e->getMessage().')';

            if ($diagnostics === null) {
                $this->error($message);
            } else {
                $diagnostics->writeln($message, OutputInterface::OUTPUT_RAW);
            }

            return self::FAILURE;
        }
    }

    /** Whether the connection the failed query ran on answers a trivial one at all. */
    private function databaseAnswers(string $connection): bool
    {
        try {
            DB::connection($connection)->select('select 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
