<?php

namespace App\Console\Commands\Bridge;

use App\Bridge\Adapters\EventDto;
use App\Bridge\Dispatch\DispatchService;
use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Support\UntrustedText;
use App\Models\AgentDispatch;
use App\Models\WebhookEvent;

/**
 * Re-run dispatch for a stored event. Errored dispatch rows (processed_at null)
 * re-run; succeeded rows are skipped — so replay never re-fires a channel_push /
 * spawn_detached that a completed dispatch already sent. ⚠ `delivered` on such a row
 * does not mean the seat RECEIVED that push (card#9172/DL-370): a channel_push leg is
 * unconfirmed — at best accepted by its transport — which is why the skip is stated as
 * "already sent" rather than "already delivered". The skip itself is unchanged, and it
 * still keys on `outcome`/`processed_at` exactly as before. --agent scopes to one agent;
 * --force clears processed_at first so succeeded rows re-run too. It clears the rows of every
 * agent the run is for (subscribed, and named by --agent if given) before the first one runs,
 * and no other row. When a durable handler throws, the agents after it still run, and the first
 * such failure then escapes this command: it exits 1 and prints that error instead of the line per
 * agent. An agent that failed keeps an empty result, and so does each one behind an error that ends
 * the run (the inbox, a database that stays down); a replay without --force runs exactly those.
 *
 * Also exits non-zero when no subscribed agent matches or an agent's classifier throws again.
 *
 * An event whose payload retention has NULLED is REFUSED, not replayed — see the
 * guard in handleGuarded(). That makes the `null_payloads_older_than` window the
 * replay window in fact and not only by intent (DL-315).
 *
 * DispatchService is resolved LAZILY in handle(), NOT constructor-injected — the
 * bind reads every agent YAML, and console bootstrap instantiates every command,
 * so injecting it here would make one malformed YAML crash EVERY artisan command
 * (incl. bridge:check, the pre-flight). #2054.
 */
class ReplayCommand extends BridgeCommand
{
    protected $signature = 'bridge:replay {id : the webhook_events.id} {--agent= : scope to one agent} {--force : re-run even already-succeeded agents}';

    protected $description = 'Re-dispatch a stored webhook event (recovery for errored/missed dispatches)';

    public function handle(): int
    {
        return $this->guardDatabase($this->handleGuarded(...));
    }

    private function handleGuarded(): int
    {
        $event = WebhookEvent::query()->find((int) $this->argument('id'));
        if ($event === null) {
            $this->error("no webhook_event with id {$this->argument('id')}");

            return self::FAILURE;
        }

        // ⛔ REFUSE, NEVER RECONSTRUCT — and BEFORE the --force reset below, so a
        // refusal touches no ledger row. A nulled payload is MISSING data, not an
        // empty one, and nothing downstream can tell the difference: the read-time
        // `is_array($payload) ? $payload : []` this replaces handed `[]` to the
        // classifier, `InboxOnlyClassifier` does not throw on it (it returns a valid
        // Intent with a null subject and a `<unnamed>` summary), `DispatchService`
        // appended that line to the agent's durable inbox.jsonl and fired a live wake
        // carrying it, and the row was stamped `delivered` with its error_message
        // cleared — rc 0, `replayed event N`, and nothing anywhere recording that the
        // content was invented. Measured on this exact input before the guard existed.
        // Since DL-315 the nulling leg is ON by default, so this is the state of every
        // event past the payload window on every install that upgrades.
        //
        // ⛔ `=== null` IS THE WHOLE POPULATION, and it is deliberately the SAME FACT
        // `bridge:stats` reads as `whereNull('payload')` — one predicate over one column,
        // so the two surfaces cannot disagree about which rows replay refuses. A wider
        // `! is_array` also refuses a JSON scalar, which NO write path in this app can
        // produce: the only writers of the column are `DispatchService::dispatch()`,
        // whose `array $payload` parameter is the type check, and retention's
        // `update(['payload' => null])`, which writes SQL NULL. That unreachable arm was
        // not free — SQL has no portable `! is_array` over a JSON column, so stats kept
        // the narrow predicate and labelled the row it could not count `replayable`: the
        // exact false claim DL-315 Decision 7 removes, re-minted one row down. If a
        // future write path can ever store a non-array, this guard and the stats
        // predicate move together or the divergence comes back.
        $payload = $event->payload;
        if ($payload === null) {
            $this->error("event {$event->id}: no replayable payload (NULL — nulled by retention: "
                .'BRIDGE_RETENTION_NULL_PAYLOADS_OLDER_THAN, default 7d, DL-315). Replay cannot '
                .'reconstruct it, and dispatching an empty payload in its place would stage a '
                .'FABRICATED intent to the agent inbox and wake the seat with it. Nothing was '
                .'dispatched and no dispatch row was touched — `bridge:inspect` still shows the event '
                .'row. To keep future payloads replayable, widen the window and re-run '
                .'`php artisan config:cache` (a .env edit alone is inert under a cached config).');

            return self::FAILURE;
        }

        $onlyAgent = $this->strOption('agent');

        // Resolve here (not at construction) so a malformed config surfaces as a
        // clean message on THIS command only, never a boot-time crash of all — and
        // BEFORE the --force reset, which must not erase a result no run will replace.
        try {
            $dispatcher = app(DispatchService::class);
            $recipients = $dispatcher->recipients($event->provider, $event->scope_id, $onlyAgent);
        } catch (ConfigException $e) {
            $this->error('config error — run `php artisan bridge:check` to diagnose ('.$e->getMessage().')');

            return self::FAILURE;
        }
        if ($recipients === []) {
            $this->error("event {$event->id}: ".($onlyAgent !== null ? "no agent named '{$onlyAgent}' is" : 'no agent is')
                ." subscribed to {$event->provider}:{$event->scope_id}, so nothing was replayed and no dispatch row was touched");

            return self::FAILURE;
        }

        if ($this->option('force')) {
            $query = $event->dispatches()->whereIn('agent_name', $recipients);
            // Reset the WHOLE terminal tuple, not just processed_at: the re-run can
            // exit via a non-terminal path (durable-handler throw / config throw →
            // 5xx) that reaches no mark*() stamper, which would otherwise leave the
            // prior pass's outcome/reason/error_message next to the now-null
            // processed_at — the exact inconsistency DL-036 exists to prevent.
            $cleared = $query->update([
                'processed_at' => null,
                'outcome' => null,
                'reason' => null,
                'error_message' => null,
            ]);
            $this->warn("--force: reset {$cleared} dispatch row(s) for re-run");
        } else {
            // Without --force, dispatch() skips rows already marked processed_at —
            // INCLUDING gate-dropped ones (a drop is marked processed, DL-036). A
            // replay-after-gate-fix would then silently no-op for exactly the rows
            // you want to re-run. Surface the skip + how many were gate-dropped.
            $processed = AgentDispatch::query()
                ->where('webhook_event_id', $event->id)
                ->whereNotNull('processed_at')
                ->whereIn('agent_name', $recipients)
                ->count();
            if ($processed > 0) {
                $dropped = AgentDispatch::query()
                    ->where('webhook_event_id', $event->id)
                    ->whereNotNull('processed_at')
                    ->where('outcome', AgentDispatch::OUTCOME_DROPPED)
                    ->whereIn('agent_name', $recipients)
                    ->count();
                $this->warn("skipping {$processed} already-processed dispatch row(s)"
                    .($dropped > 0 ? " — {$dropped} were gate-DROPPED (recoverable after a gate fix)" : '')
                    .'; pass --force to re-run them.');
            }
        }

        $dto = new EventDto(
            deliveryId: $event->delivery_id,
            scopeId: $event->scope_id,
            eventType: $event->event_type,
            actorId: $event->actor_id,
        );
        $ran = $dispatcher->dispatch($event->provider, $event->scope_id, $dto, $payload, $onlyAgent);

        return $this->report($event, $ran);
    }

    /** @param  list<AgentDispatch>  $ran */
    private function report(WebhookEvent $event, array $ran): int
    {
        if ($ran === []) {
            $this->info("event {$event->id}: nothing was replayed, every agent this run reaches has already processed it");

            return self::SUCCESS;
        }

        $rc = self::SUCCESS;
        foreach ($ran as $dispatch) {
            $notes = array_filter([$dispatch->reason, $dispatch->error_message], static fn (?string $n): bool => $n !== null);
            $ended = "agent {$dispatch->agent_name}: {$dispatch->outcome}"
                .($notes !== [] ? ' — '.UntrustedText::forOperator(implode('; ', $notes)) : '');
            if ($dispatch->outcome === AgentDispatch::OUTCOME_ERRORED) {
                $this->error("event {$event->id} FAILED for {$ended}");
                $rc = self::FAILURE;
            } else {
                $this->info("replayed event {$event->id} for {$ended}");
            }
        }

        return $rc;
    }
}
