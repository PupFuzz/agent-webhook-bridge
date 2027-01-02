<?php

namespace App\Bridge\Check;

use App\Bridge\Console\WritesTextVerbatim;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Support\UntrustedText;
use Illuminate\Console\Concerns\InteractsWithIO;
use Illuminate\Console\OutputStyle;

/**
 * The operator's text report of one `bridge:check` run; {@see CheckJsonRenderer} is the other renderer.
 * One instance serves one run, because it counts what it rendered. It does not escape the
 * control characters in a finding: the check does that, where it interpolates the foreign value.
 */
final class CheckTextRenderer
{
    use InteractsWithIO, WritesTextVerbatim {
        WritesTextVerbatim::line insteadof InteractsWithIO;
    }

    /** Findings, not checks: a per-agent check can report one for each agent. */
    private int $unvalidatedCount = 0;

    public function __construct(OutputStyle $output)
    {
        $this->setOutput($output);
    }

    /** Render one slot's findings. Returns false when one of them is a `fail`. */
    public function emitReport(CheckReport $report): bool
    {
        $ok = true;
        foreach ($report->findings() as $finding) {
            if (! $this->emitFinding($finding)) {
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * Render one finding. Returns false only on a `fail`, the one severity that changes the exit code.
     * Each `match` lists every severity, so a new one cannot print green or pass without a decision.
     * The marker is text because the console strips colour. `unvalidated` has no colour: green would
     * certify a check that did not run, and yellow would nag an install that has nothing to correct.
     */
    public function emitFinding(Finding $finding): bool
    {
        if ($finding->severity === Severity::Unvalidated) {
            $this->unvalidatedCount++;
        }

        match ($finding->severity) {
            Severity::Fail => $this->error('FAIL: '.$finding->message),
            Severity::Warn => $this->warn('WARN: '.$finding->message),
            Severity::Unvalidated => $this->line('UNVALIDATED: '.$finding->message),
            Severity::Ok => $this->info('OK: '.$finding->message),
        };

        return match ($finding->severity) {
            Severity::Fail => false,
            Severity::Warn, Severity::Unvalidated, Severity::Ok => true,
        };
    }

    public function unvalidatedCount(): int
    {
        return $this->unvalidatedCount;
    }

    /** @param  list<NextStep>  $nextSteps */
    public function emitClosing(CheckInventory $inventory, array $nextSteps): void
    {
        $this->emitInventory($inventory);

        // It claims only the legs that reported being unable to measure. A leg that did not notice
        // can have printed a wrong verdict, so the sentence must not call the rest silent.
        if ($this->unvalidatedCount > 0) {
            $this->line("{$this->unvalidatedCount} finding(s) reported `unvalidated` — not a failure, and not a pass either: those legs could not answer their own question, so this run says nothing about what they would have found (see the lines above). This counts the legs that REPORTED being unable to measure; a leg that failed to notice it measured nothing is not counted here — it may say nothing, or say what it would have concluded.");
        }

        foreach ($this->nextStepsOutput($nextSteps) as $line) {
            $this->line($line);
        }
    }

    public function emitInventory(CheckInventory $inventory): void
    {
        foreach ($this->inventoryOutput($inventory) as [$channel, $message]) {
            match ($channel) {
                'line' => $this->line($message),
                'warn' => $this->warn($message),
            };
        }
    }

    /**
     * What the inventory prints, as a value, so a test can read whether a warning is printed. `ran`
     * counts check ids: a per-agent check that reached two of three agents counts once. Both warnings
     * disclose a defect of `bridge:check` itself and leave the exit code alone.
     *
     * @return list<array{0: 'line'|'warn', 1: string}>
     */
    public function inventoryOutput(CheckInventory $inventory): array
    {
        $reported = $inventory->count(CheckDisposition::Reported);
        $silent = $inventory->count(CheckDisposition::Silent);
        $notRequested = $inventory->count(CheckDisposition::NotRequested);

        $parts = ["checks: {$inventory->registered()} registered"];
        $parts[] = "{$inventory->ran()} ran ({$reported} reported above, {$silent} with nothing to report)";
        if ($notRequested > 0) {
            $parts[] = $notRequested === 1
                ? '1 opt-in probe not requested'
                : "{$notRequested} opt-in probes not requested";
        }
        $notRun = $inventory->count(CheckDisposition::NotRun);
        if ($notRun > 0) {
            // Never `not applicable`: some of the reasons say that the run could not look.
            $reasons = $inventory->notRunReasons();
            $parts[] = $reasons === []
                ? "{$notRun} did not run"
                : "{$notRun} did not run (".implode('; ', $reasons).')';
        }

        $out = [['line', implode(' · ', $parts)
            .". All {$inventory->registered()} are accounted for — nothing was skipped uncounted."]];

        $unexplained = $inventory->unexplainedNotRun();
        if ($unexplained !== []) {
            $out[] = ['warn', 'bridge:check internal: '.count($unexplained).' registered check(s) did not run and this command did not record why ('
                .implode(', ', $unexplained).'). The run above is still complete, but that is a bug in bridge:check — please report it.'];
        }

        $undeclaredSilent = $inventory->undeclaredSilent();
        if ($undeclaredSilent !== []) {
            $out[] = ['warn', 'bridge:check internal: '.count($undeclaredSilent).' registered check(s) ran, reported nothing, and did not declare that silence ('
                .implode(', ', $undeclaredSilent).'). Their result is counted above but unjudged — that is a bug in bridge:check, please report it.'];
        }

        return $out;
    }

    /**
     * The NEXT STEPS block, and nothing when no step is outstanding: operators skip a block that always
     * prints. No glyphs, indents or runs of spaces: `laravel/pao` rewrites those when an AI agent runs
     * the command, and that agent is this block's reader.
     *
     * @param  list<NextStep>  $steps
     * @return list<string>
     */
    public function nextStepsOutput(array $steps): array
    {
        if ($steps === []) {
            return [];
        }

        $total = count($steps);
        // It says both: the block moves no exit code, but a line can point at a fault that does.
        $out = ["NEXT STEPS — {$total} item(s) on this install are not wired end to end, across board tools (the two-way board window: read, file and correct your own cards from your agent session) and the github subscriptions this install declares. One line each, naming the ONE command to run next. THIS BLOCK adds no check and no verdict of its own and moves no exit code — every fault a line points at is already reported above, at its own severity, and some of those DO fail the run."];

        foreach ($steps as $i => $step) {
            $n = $i + 1;
            $out[] = "next step {$n}/{$total} — {$step->agent}: ".$this->nextStepSentence($step);
        }

        return $out;
    }

    private function nextStepSentence(NextStep $step): string
    {
        $doc = "See {$step->doc}.";
        $escapedScope = UntrustedText::forOperator((string) $step->scope);

        return match ($step->state) {
            // The run cannot read a seat's role, so both roles are named. The opt-out is named too:
            // without it, an agent that needs no block could never silence this line.
            NextStepState::NoBlock => "no `board_tools:` block in {$step->agent}.yml, so this agent has no board window at all — no reading, filing or correcting its own cards from inside its session, and no `ci_await`. Whether it needs one is decided by the seat's ROLE, which this run cannot read from the YAML: A PM OR SOLO SEAT ALWAYS GETS BOARD TOOLS — run `{$step->command}`; it prints a paste-ready `board_tools:` skeleton (it never edits YAML); paste that into {$step->agent}.yml and re-run bridge:check. An IMPL seat needs no kanban token — every card write through the bridge is made with the bridge's writeback token — and either block works for it: a scope-less one (`board_tools:` with `enabled: true` and no board scope, serving only the CI tools) or a scoped one. For an agent that needs no `board_tools:` block at all, put `board_tools:` with `enabled: false` under it in {$step->agent}.yml — that records the decision, and this line goes away. {$doc}",

            // Nothing is known to be broken, so it sends the reader to `sudo`, not to provision again.
            NextStepState::BridgeSideUnverified => "a `board_tools:` block is present, and THIS BRIDGE's half of the door COULD NOT BE VERIFIED FROM HERE — a leg above says which read this run was refused (the pinned authorized_keys line, because this run was not root; or the bearer token file, which this process could not see or read). That is not a fault and this is not evidence the half is broken. If this agent is on ssh, first make sure that `board_tools.ssh_account` is set in {$step->agent}.yml: without it, a run as root looks at the files of root. Then re-run as the account that can read it: `{$step->command}`. Do NOT re-provision on the strength of this line alone. {$doc}",

            NextStepState::BridgeSideIncomplete => "a `board_tools:` block is present, but THIS BRIDGE's half of the door was MEASURED and is not usable yet — the leg that found it is one of the board_tools lines above, with its own cause and cure. Run `{$step->command}`: for an http agent it mints or names the bearer fault, for an ssh agent it prints the per-agent setup packet. {$doc}",

            // `--probe-tools` is ruled out by name: it stamps the same ledger row from this box.
            NextStepState::SeatSideUnreported => "the bridge half is wired and the CALLING SEAT's half is NOT VERIFIABLE FROM HERE — the bridge may not read the seat's own .mcp.json or keypair (DL-229, an account may only read its own files) — and this install has recorded no successful board-tools call for this agent. Wire the seat, then ask the seat to make ".($step->seatCall !== null ? "ONE {$step->seatCall} call" : 'ONE call (but this agent is served NO tool — its ci_tools line says why)')." and re-run `{$step->command}`. Do NOT clear this line with --probe-tools: that probe stamps the same ledger row from THIS box, so it would report the seat as reporting without the seat ever having called. {$doc}",

            // The github arms quote the first words of the finding that owns the cause and the fix.
            NextStepState::GithubWebhookMissing => "nothing upstream wakes {$step->agent} for the github subscription {$escapedScope}: the repo has no webhook delivering to this install's receiver. Someone with `admin:repo_hook` on {$escapedScope} adds one by hand, with the values on the `fix:` line of the \"github webhook: {$escapedScope}\" FAIL; no command on this box can. Then run `{$step->command}` to confirm it took. {$doc}",

            // No hook is advised: where another install maps this repo to the same board, it is a second mover.
            NextStepState::GithubWebhookOtherHooksOnly => "nothing upstream wakes {$step->agent} for the github subscription {$escapedScope}: the repo carries webhooks and NONE of them delivers to this install's receiver. ⛔ DO NOT ADD A HOOK ON THE STRENGTH OF THIS LINE: another bridge install may already move this repo's cards on the same board. Do what the `fix:` line of the \"github webhook: {$escapedScope}\" FAIL says, in its order. Then run `{$step->command}` to confirm. {$doc}",

            // An inference, and it says so: a quiet repo produces it too.
            NextStepState::GithubDeliverySilent => "this install has RECORDED NO RECENT DELIVERY for the github subscription {$escapedScope} of {$step->agent}. That is an inference from SILENCE, not a measured fault: a genuinely quiet repo reads the same. If the repo is active, follow the `fix:` line of the \"github delivery history: {$escapedScope}\" WARN, then run `{$step->command}`. {$doc}",
        };
    }
}
