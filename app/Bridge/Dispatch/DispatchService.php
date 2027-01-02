<?php

namespace App\Bridge\Dispatch;

use App\Bridge\Adapters\EventDto;
use App\Bridge\Classifiers\CoordinationClassifier;
use App\Bridge\Contracts\Classifier;
use App\Bridge\Contracts\DurableReaction;
use App\Bridge\Contracts\EmitsWritebackReactions;
use App\Bridge\Exceptions\ConfigException;
use App\Bridge\IdleNudge\IdleNudgeConfig;
use App\Bridge\Support\AdvisoryNotice;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\AgentRegistry;
use App\Bridge\Support\ClassifierResolver;
use App\Bridge\Support\DbClock;
use App\Bridge\Support\EchoSuppression;
use App\Bridge\Support\HandlerRegistry;
use App\Bridge\Support\InstallGuard;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\SignalAllowlist;
use App\Bridge\Support\SubscriptionRegistry;
use App\Bridge\Writeback\OwedWriteQueue;
use App\Models\AgentDispatch;
use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * The synchronous per-agent dispatch loop (the plan's keystone). Runs inline in
 * the webhook request: store the event, then for each subscribed agent classify
 * → stage intents → run handlers → mark the dispatch done. Returns to the
 * controller (which acks 200) only when no agent's turn threw.
 *
 * Failure treatment is split by transience/phase (implementation requirement 1),
 * NOT by exception class:
 *  - (A) classify throws  → record error, leave the dispatch ERRORED
 *        (processed_at null), continue. The webhook still acks 200 — a
 *        deterministic classifier bug must not 5xx into an ~11-day retry storm;
 *        the operator fixes it and runs bridge:replay.
 *  - (B) intent staging throws → propagate (NOT caught) → 5xx → upstream
 *        redelivers once the durable substrate recovers.
 *  - (C) handler/push throws → record a note but mark the dispatch DONE — the
 *        intent is already durable in the inbox (B), and an idle-agent
 *        connection-refused is NORMAL, not a delivery failure. The
 *        note is preserved (not cleared) for observability; bridge:replay
 *        --force can re-run it.
 *  - per-agent durability writes (processed_at) are uncaught → 5xx.
 *  - (D) a DURABLE handler (DL-009) is not called directly: its target is recorded as an
 *        owed write and applied through {@see OwedWriteQueue::drain()} — the one apply path,
 *        shared with the scheduled sweep (card#10849 / DL-440). A RATE LIMIT (408/429) is
 *        caught there and leaves the write queued: the dispatch is still marked delivered
 *        (answering 200), with a note saying the write is owed, and every other target, push
 *        and agent runs. Any OTHER durable failure → 5xx, once every durable target of this
 *        agent has been recorded and tried and the agents after it have run ({@see DurableWriteFailed}).
 *        Every other throw that leaves an agent's turn, a database error among them, ends the loop.
 *        The FIRST failure is the one thrown.
 *
 * NO DB::transaction wraps the loop (implementation requirement 2): each
 * agent's processed_at commit must persist as it happens, so a redelivery after a
 * 5xx runs only the agents that are not done rather than re-running — and
 * re-firing — every agent.
 */
final class DispatchService
{
    private readonly OwedWriteQueue $owed;

    public function __construct(
        private SubscriptionRegistry $subscriptions,
        private AgentRegistry $agents,
        private HandlerRegistry $handlers,
        private IntentLog $intentLog,
    ) {
        $this->owed = new OwedWriteQueue($handlers, $subscriptions);
    }

    /**
     * @param  array<mixed>  $payload  the parsed event body
     * @param  ?string  $onlyAgent  when set, dispatch to only this agent (used by bridge:replay --agent)
     * @return list<AgentDispatch> the row of each agent this call ran, holding how it ended; an
     *                             agent whose row was already processed did not run and is absent
     */
    public function dispatch(string $provider, string $scopeId, EventDto $dto, array $payload, ?string $onlyAgent = null): array
    {
        $this->refuseCrosstalk();

        /** @var WebhookEvent $event */
        $event = $this->dedupCreate(
            WebhookEvent::class,
            [
                'delivery_id' => $dto->deliveryId,
                'provider' => $provider,
                'scope_id' => $scopeId,
                'event_type' => $dto->eventType,
                'actor_id' => $dto->actorId,
                'payload' => $payload,
            ],
            ['delivery_id' => $dto->deliveryId],
        );
        $event->refresh();   // load the DB-default received_at for stable inbox ts

        // Silent-drop warn dedup, keyed agent|targetId. Declared HERE, not inside
        // the loop: the two wanted scopes are "within one result" and "across the
        // agents of one event" (a per-agent loop-local would collapse the second,
        // and an instance property would add an unwanted third across dispatch()
        // calls on the bound instance).
        $warned = [];
        $ran = [];
        $failure = null;

        // Reads the per-agent YAMLs (fail-closed: a malformed
        // config throws here → 5xx → redelivered once fixed).
        foreach ($this->matching($provider, $scopeId, $onlyAgent) as $agent) {
            try {
                $dispatch = $this->dispatchTo($agent, $event, $dto, $payload, $provider, $scopeId, $warned);
                if ($dispatch !== null) {
                    $ran[] = $dispatch;
                }
            } catch (Throwable $e) {
                $cause = $e instanceof DurableWriteFailed ? $e->cause : $e;
                if ($failure !== null) {
                    $this->warnFurtherFailure('the event failed for a further agent', $cause, ['agent' => $agent->agentName, 'event' => $event->id]);
                }
                $failure ??= $cause;
                if (! $e instanceof DurableWriteFailed) {
                    break;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $ran;
    }

    /**
     * One agent's turn in the loop: gate → classify → strip → deliver.
     *
     * @param  array<mixed>  $payload
     * @param  array<string, true>  $warned
     * @return ?AgentDispatch the row, holding how the run ended; null when a prior delivery already processed it
     */
    private function dispatchTo(AgentConfig $agent, WebhookEvent $event, EventDto $dto, array $payload, string $provider, string $scopeId, array &$warned): ?AgentDispatch
    {
        /** @var AgentDispatch $dispatch */
        $dispatch = $this->dedupCreate(
            AgentDispatch::class,
            ['webhook_event_id' => $event->id, 'agent_name' => $agent->agentName],
            ['webhook_event_id' => $event->id, 'agent_name' => $agent->agentName],
        );
        if ($dispatch->processed_at !== null) {
            return null;   // already done on a prior delivery → redelivery-skip
        }

        $actor = $this->agents->actorFromEvent($provider, $dto->actorId, $payload);

        // Resolved BEFORE the gates because the gates' disposition depends
        // on the classifier's marker (DL-203) — the marker cannot be read
        // without loading the class. A CATCHABLE resolution failure (missing
        // class, not-a-Classifier, ConfigException) is the same deterministic
        // config error as a classify throw → treatment A (record + ack 200).
        // A DL-025 stale-signature classifier is an UNCATCHABLE E_COMPILE_ERROR
        // that fatals here as it already does on every ungated event —
        // `bridge:check`'s out-of-process probeLoadable is the pre-deploy gate
        // for that, and hoisting widens WHICH events hit it (a gated stream no
        // longer acks 200 first), it does not create the failure mode.
        try {
            $classifier = ClassifierResolver::for($agent);
        } catch (Throwable $e) {
            $this->recordError($dispatch, $e);

            return $dispatch;
        }

        $stripToMachine = $provider === 'github' && $classifier instanceof EmitsWritebackReactions;

        [$gateReason, $advisorySubject] = $this->gate($agent, $event, $dto, $payload, $provider, $scopeId, $classifier, $actor, $stripToMachine);
        if ($gateReason !== null && ! $stripToMachine) {
            $this->markDropped($dispatch, $gateReason);

            return $dispatch;
        }

        // (A) classify — application error → record + continue (no 5xx).
        // A throw on an already-gate-flagged dispatch is STILL treatment A
        // (ruled, DL-203): the classifier error is real and must stay
        // replayable regardless of how the gate would have disposed of it.
        try {
            $ctx = new ClassifyContext($dto->eventType, $payload, $actor, $provider, $scopeId, $agent, $this->subscriptions, $this->agents);
            $result = $classifier->classify($ctx);
        } catch (Throwable $e) {
            $this->recordError($dispatch, $e);

            return $dispatch;
        }

        if ($gateReason === null && $this->isReattributedEcho($provider, $agent, $result)) {
            if (! $stripToMachine) {
                $this->markDropped($dispatch, 'echo: own write (reattributed author)');

                return $dispatch;
            }
            $gateReason = 'echo: own write (reattributed author)';
        }

        if ($gateReason !== null) {
            $result = $this->stripped($result, $advisorySubject);
            if ($result === null) {
                $this->markDropped($dispatch, $gateReason);

                return $dispatch;
            }
            if ($result->intents !== []) {
                $gateReason = null;   // the notice IS this event's agent surface: delivered, not suppressed
            }
        }

        $this->deliverOnce($result, $agent, $event, $dispatch, $classifier, $gateReason, $provider, $scopeId, $warned);

        return $dispatch;
    }

    /**
     * The echo and signal gates, before classify.
     *
     * Echo/signal are AGENT-SURFACE concerns, not dispatch concerns
     * (DL-203): for a github writeback-emitting classifier a gate hit
     * means classify-then-STRIP (inbox/wake surface removed, machine
     * writeback preserved — the agent's own PR merge must still move
     * its card) instead of a wholesale drop. Everything else keeps the
     * cheap pre-classify drop byte-identical — the provider gate keeps
     * the kanban global-echo stream (the writeback identity's own
     * card_updated echo, incl. a kanban-triage marker seat) off the
     * classify path entirely.
     *
     * @param  array<mixed>  $payload
     * @return array{?string, ?string} the reason a gate hit, and the advisory subject that survives its strip
     */
    private function gate(AgentConfig $agent, WebhookEvent $event, EventDto $dto, array $payload, string $provider, string $scopeId, Classifier $classifier, Actor $actor, bool $stripToMachine): array
    {
        // Filtered out before classify → a gate-drop, not a delivery (DL-036).
        $gateReason = null;
        // A dependency-advisory notice is opened by an automation account no `treat_as_signal`
        // list names, and its wake is default-ON (DL-506). It rides the DL-203 strip
        // past the SIGNAL gate only — never the echo gate — and keeps nothing but its own
        // subject, so every other surface of a non-signal event stays suppressed.
        $advisorySubject = null;
        if ($this->isEcho($provider, $agent, $actor)) {
            $gateReason = 'echo: own write';
            $this->warnAccountEchoUnderReattribution($provider, $agent, $classifier, $actor, $event);
        } elseif (! $this->isSignal($agent, $actor)) {
            $gateReason = 'actor is not a signal';
            $advisorySubject = $stripToMachine
                ? AdvisoryNotice::of($agent, $provider, $scopeId, $dto->eventType, $payload)?->subjectId
                : null;
        }

        return [$gateReason, $advisorySubject];
    }

    /**
     * Shared-identity echo completion (DL-005): the pre-classify echo
     * gate could only match the raw id for a shared upstream
     * account (Actor.name was null by design, DL-002). If the classifier
     * recovered WHO PERFORMED THIS EVENT, re-run the SAME per-agent echo
     * check on that — drop the agent's OWN write (a different shared-id
     * agent's write has a non-self name and stays). No-op when the
     * classifier left reattributedActor null, and redundant when a
     * pre-classify gate already flagged the dispatch.
     *
     * NULL DELIVERS, AND THAT IS THE CONTRACT (DL-253): a name here is a
     * claim that this agent WROTE this event, so a classifier that cannot
     * evidence the actor must leave it null rather than substituting a
     * related name. Feeding it the thread's AUTHOR — the shape shipped
     * until DL-253 — dropped a counterparty's bodyless action on a thread
     * the serving agent had opened, as that agent's own write.
     */
    private function isReattributedEcho(string $provider, AgentConfig $agent, ClassifyResult $result): bool
    {
        return $result->reattributedActor !== null && $this->isEcho($provider, $agent, $result->reattributedActor);
    }

    /**
     * The DL-203 strip: a gate hit on a github writeback classifier
     * removes the agent-facing surface — every intent (so inbox staging
     * AND the route_intents synthesis derive nothing) and every
     * non-DurableReaction target (fail-closed: an unmarked or
     * unregistered custom handler is agent-facing until marked durable,
     * so a classifier bug can't leak an own-write wake/spawn). Nothing
     * machine-facing left → the gate wins whole, recorded under its
     * ORIGINAL reason (never 'classifier emitted no reactions' — the
     * classifier may well have emitted; the gate ate it). The one agent
     * surface it keeps is a non-signal advisory notice's (DL-506).
     *
     * @return ?ClassifyResult null when nothing is left to deliver
     */
    private function stripped(ClassifyResult $result, ?string $advisorySubject): ?ClassifyResult
    {
        $machineTargets = array_values(array_filter(
            $result->targets,
            fn (ReactionTarget $t): bool => $this->handlers->resolve($t->handler) instanceof DurableReaction,
        ));
        $advisory = $advisorySubject === null ? null : $this->onlyAdvisory($result, $advisorySubject);
        if ($machineTargets === [] && $advisory === null) {
            return null;
        }

        return new ClassifyResult(
            targets: [...$machineTargets, ...($advisory->targets ?? [])],
            intents: $advisory->intents ?? [],
            once: $advisory?->once,
        );
    }

    /**
     * Once keys (card#12576): claimed HERE, past every gate that can still
     * suppress this delivery and before anything is staged, so a claim means this
     * delivery is delivering. A gate-stripped result carries no key but an
     * advisory notice's, which governs the one subject the strip kept. Losing removes
     * only the subject the key governs; the rest of the result is delivered.
     *
     * @param  array<string, true>  $warned
     */
    private function deliverOnce(ClassifyResult $result, AgentConfig $agent, WebhookEvent $event, AgentDispatch $dispatch, Classifier $classifier, ?string $gateReason, string $provider, string $scopeId, array &$warned): void
    {
        $once = $result->once;
        if ($once !== null && ! OnceLedger::claim($agent->agentName, $once, (int) $event->id)) {
            $lostReason = $once->lostReason;
            $result = $this->withoutSubject($result, $once->subjectId);
            $once = null;
            if ($result->intents === [] && $result->targets === []) {
                $this->markDropped($dispatch, $lostReason);

                return;
            }
        }

        try {
            $this->deliver($result, $agent, $event, $dispatch, $classifier, $gateReason, $provider, $scopeId, $warned);
        } catch (Throwable $e) {
            // A 5xx GitHub never retries: give the key back so a later twin delivers.
            if ($once !== null) {
                OnceLedger::release($agent->agentName, $once, (int) $event->id);
            }
            throw $e;
        }
    }

    /**
     * The names of the agents {@see self::dispatch()} would reach with the same arguments, for a
     * caller that changes dispatch rows before it dispatches. Refuses a crosstalk-mismatched DB as
     * dispatch does, so that such a change never lands in another install's database.
     *
     * @return list<string>
     */
    public function recipients(string $provider, string $scopeId, ?string $onlyAgent = null): array
    {
        $this->refuseCrosstalk();

        return array_map(static fn (AgentConfig $a): string => $a->agentName, $this->matching($provider, $scopeId, $onlyAgent));
    }

    /** @return list<AgentConfig> */
    private function matching(string $provider, string $scopeId, ?string $onlyAgent): array
    {
        return array_values(array_filter(
            $this->subscriptions->subscribedTo($provider, $scopeId),
            static fn (AgentConfig $a): bool => $onlyAgent === null || $a->agentName === $onlyAgent,
        ));
    }

    /**
     * Refuse to write to a crosstalk-mismatched DB (DL-001). In the receiver this is a 5xx
     * (fail-closed): kanban-board holds the event and redelivers once the operator fixes the
     * install, rather than letting a -dev install write into the prod DB (or vice versa).
     */
    private function refuseCrosstalk(): void
    {
        if (($crosstalk = InstallGuard::dsnCrosstalk()) !== null) {
            throw new ConfigException($crosstalk);
        }
    }

    /**
     * The `impl_advisory` intent for `$subjectId` in `$result`, its `channel_push` targets and its
     * once key — what a non-signal advisory notice keeps through the strip (DL-506) — or null when
     * the classifier emitted no such intent. Keyed on the KIND as well as the subject, so no other
     * classifier's intent rides the bypass by sharing a subject id.
     */
    private function onlyAdvisory(ClassifyResult $result, string $subjectId): ?ClassifyResult
    {
        $intents = array_values(array_filter($result->intents, static fn (Intent $i): bool => $i->kind === AdvisoryNotice::KIND && $i->subjectId === $subjectId));
        if ($intents === []) {
            return null;
        }

        return new ClassifyResult(
            targets: array_values(array_filter($result->targets, static fn (ReactionTarget $t): bool => $t->handler === HandlerRegistry::CHANNEL_PUSH && $t->targetId === $subjectId)),
            intents: $intents,
            once: $result->once?->subjectId === $subjectId ? $result->once : null,
        );
    }

    /**
     * The result without `$subjectId`'s intents and `channel_push` targets — what losing a once
     * claim removes ({@see OnceKey}).
     */
    private function withoutSubject(ClassifyResult $result, string $subjectId): ClassifyResult
    {
        return new ClassifyResult(
            targets: array_values(array_filter($result->targets, static fn (ReactionTarget $t): bool => ! ($t->handler === HandlerRegistry::CHANNEL_PUSH && $t->targetId === $subjectId))),
            intents: array_values(array_filter($result->intents, static fn (Intent $i): bool => $i->subjectId !== $subjectId)),
            reattributedActor: $result->reattributedActor,
            dropReason: $result->dropReason,
        );
    }

    /**
     * Steps (B)–(C) and the ledger verdict for one agent's surviving result.
     *
     * @param  array<string, true>  $warned
     */
    private function deliver(ClassifyResult $result, AgentConfig $agent, WebhookEvent $event, AgentDispatch $dispatch, Classifier $classifier, ?string $gateReason, string $provider, string $scopeId, array &$warned): void
    {
        // (B) inbox staging — durability; an IO failure propagates → 5xx.
        // intents is a list, so $index is the intent's array index (the
        // stable per-event identity IntentLog needs).
        foreach ($result->intents as $index => $intent) {
            $this->intentLog->stage($agent, $event, $intent, $index);
        }

        // AFTER staging, deliberately: the warn claims the inbox backstop will
        // not carry this subject, which is a classifier-authoring claim only
        // once staging itself succeeded — a staging throw (B) propagates first
        // and an event that never staged is owed no such claim.
        $this->warnUnpairedPushes($event, $result, $agent, $classifier, $warned);

        // (C) handlers — durable-first, then best-effort (DL-009).
        // Same-event coalescing: collapse targets sharing a (handler,
        // debounceKey) (last-wins) so a classifier emitting duplicate buckets
        // fires each handler once. The handler is part of the key so two
        // DISTINCT handlers sharing a debounceKey (default debounceKey is the
        // targetId) don't clobber each other — e.g. a channel_push and a
        // log_intent for the same subject both run. No cross-delivery debounce
        // in the synchronous model (debounceSeconds is advisory metadata).
        $targets = [];
        foreach ($result->targets as $t) {
            $targets[$t->handler.'|'.$t->debounceKey] = $t;
        }

        // Per-agent channel routing (DL-006): channel.route_intents pushes
        // every staged intent to the agent's configured channel without the
        // classifier hand-emitting channel_push — the config-driven form of
        // EventDrivenClassifier, for fan-out where an agent is remote/idle.
        // The debounceKey is namespaced ('channel_push:<subject>') so a routed
        // push never clobbers an unrelated classifier target on the same
        // subject; it coalesces per subject like EventDrivenClassifier. The
        // shipped hand-emitting classifiers (EventDriven, Coordination) route
        // their channel_push through the guarded InboxOnlyClassifier::wakePush(),
        // which suppresses the hand-emit under route_intents (DL-191, DL-208) —
        // so pairing them with route_intents is safe (one wake). Only a RAW
        // custom classifier that emits channel_push WITHOUT wakePush() would
        // double-push here (distinct debounceKeys ⇒ both survive coalescing).
        if ($agent->channel->routeIntents) {
            foreach ($result->intents as $intent) {
                $routed = ReactionTarget::make(
                    handler: HandlerRegistry::CHANNEL_PUSH,
                    targetId: $intent->subjectId,
                    debounceKey: HandlerRegistry::CHANNEL_PUSH.':'.$intent->subjectId,
                    payload: $intent->toArray(),
                );
                $targets[$routed->handler.'|'.$routed->debounceKey] = $routed;
            }
        }
        // Partition by durability (DL-009). A DurableReaction handler performs
        // a non-loss-tolerant side effect (e.g. a card-move writeback); its
        // failure must not be swallowed as a best-effort note. Durable handlers
        // run FIRST so a durable failure is thrown BEFORE any best-effort
        // handler fires — a redelivery, where the upstream redelivers, then re-runs
        // the whole dispatch (durable handlers MUST be idempotent) without
        // re-amplifying best-effort pushes.
        $durable = [];
        $bestEffort = [];
        foreach ($targets as $target) {
            $handler = $this->handlers->resolve($target->handler);
            if ($handler instanceof DurableReaction) {
                $durable[] = $target;
            } else {
                $bestEffort[] = [$target, $handler];
            }
        }

        // Durable: treatment (D). A rate limit leaves the write OWED and is not a
        // delivery failure; anything else is thrown → 5xx, the dispatch stays
        // unprocessed (processed_at null), and the write stays owed either way —
        // retried by the subject's next event or the retry sweep, and by a
        // redelivery only where the upstream redelivers (GitHub never does, DL-183).
        $owedNotes = $this->runDurable($durable, $agent, $event, $provider, $scopeId);

        // Best-effort: a throw is a recorded note, not a delivery failure.
        $note = null;
        $unconfirmedPush = false;
        foreach ($bestEffort as [$target, $handler]) {
            // ⛔ SET ON THE ATTEMPT, NOT ON A RETURN (card#9172, operator-ruled). A
            // raise out of `handle()` is NOT evidence the push went nowhere:
            // `ChannelPushTransport::send()` ends in `->throw()`, which fires on ANY
            // non-2xx — the endpoint reached and answering — and a read timeout can
            // land after the write already did. Keying on "returned" therefore gave a
            // FAILED push the strongest word and a possibly-successful 202 the hedged
            // one, and it did so on the common case, because an idle seat's
            // connection-refused is this handler's documented normal outcome. Either
            // way the agent-facing leg is unconfirmed. WHICH failure it was is the
            // `handler_note`'s to say, and that is unchanged.
            //
            // ⭐ THIS FLAG IS WIDER THAN "REACHED A TRANSPORT", AND THE LINE IT DRIVES
            // IS WORDED FOR THE WIDER SET. `ChannelPushHandler::handle()` also raises
            // ABOVE both `ChannelPushTransport::send()` calls — no endpoint configured,
            // a method outside the allow-list, an unreadable `channel.token_path`, a
            // classifier socket outside the DL-014 prefix — and on those arms nothing
            // was written to any transport AND no `bridge channel_push:` line exists,
            // because that line is logged only after a send returns. So the aggregate
            // message below claims only what holds on EVERY arm of this flag, and the
            // stronger `accepted by transport (unconfirmed)` is left to the per-push
            // line, which is emitted exactly when it is true.
            $unconfirmedPush = $unconfirmedPush || $target->handler === HandlerRegistry::CHANNEL_PUSH;
            try {
                if ($handler === null) {
                    throw new \RuntimeException("unknown handler '{$target->handler}'");
                }
                $handler->handle($target, $agent);
            } catch (Throwable $e) {
                $note = RedactedErrorText::note($e);
                Log::warning('bridge dispatch: handler failed', [
                    'agent' => $agent->agentName, 'handler' => $target->handler,
                ] + RedactedErrorText::logContext($e));
            }
        }

        if ($bestEffort !== [] && IdleNudgeConfig::enabled()) {
            $this->stampPushAttempt($dispatch);
        }

        // A classifier that emitted no intents AND no targets (e.g. a recipient
        // filter dropped this agent) did no work — record a gate-drop, not a
        // delivery, so the ledger / inspect / replay can tell them apart (DL-036).
        // A classifier that knows WHY it emitted nothing says so (DL-467).
        if ($result->intents === [] && $targets === []) {
            $this->markDropped($dispatch, $result->dropReason ?? 'classifier emitted no reactions');
        } else {
            $this->markDelivered($dispatch, $note, $gateReason !== null ? 'echo: agent surface suppressed' : null, $unconfirmedPush, $owedNotes === [] ? null : implode('; ', $owedNotes));
        }
    }

    /**
     * Apply the durable targets the only way any durable write is applied: record each as
     * owed, then drain its subject. On the healthy path the drain applies — and deletes — the
     * row just inserted, in this request, so what it adds is a few indexed queries on a table
     * that is empty between requests. A subject that already owes an older write applies that
     * one first; one whose head is rate-limited (or being drained by a concurrent request)
     * leaves this write queued behind it.
     *
     * ALL ARE RECORDED BEFORE THE FIRST IS APPLIED, because a write that is not recorded is
     * known to no retry. One that cannot be recorded throws at once: those before it stay owed.
     *
     * ⛔ NO BRANCH ON "IS ANYTHING PENDING?" and none on arming: the insert is unconditional,
     * and the table's order is the whole ordering guarantee. A rate limit never escapes the
     * drain. Any other failure does, and the FIRST one is thrown once everything was drained,
     * as {@see DurableWriteFailed} unless it is the database's.
     *
     * @param  list<ReactionTarget>  $targets
     * @return list<string> a note for the dispatch row per write this delivery did NOT apply
     */
    private function runDurable(array $targets, AgentConfig $agent, WebhookEvent $event, string $provider, string $scopeId): array
    {
        $lanes = [];
        foreach ($targets as $target) {
            $subject = OwedWriteQueue::subjectKey($provider, $scopeId, $target->handler, $target->debounceKey);
            $this->owed->enqueue($subject, $target, $agent, $event);
            $lanes[OwedWriteQueue::laneKey($provider, $scopeId, $target->handler, $target->debounceKey)][$subject] = $target;
        }

        $failure = null;
        $notes = [];
        foreach ($lanes as $lane) {
            try {
                // The newest: an older one may already be applied by a concurrent drain.
                $this->owed->drain(array_key_last($lane));
            } catch (Throwable $e) {
                if ($failure !== null) {
                    $this->warnFurtherFailure('a further durable write of this event failed', $e, [
                        'agent' => $agent->agentName, 'event' => $event->id, 'handler' => implode(', ', array_column($lane, 'handler')), 'target_id' => array_first($lane)->targetId,
                    ]);
                }
                $failure ??= $e;

                continue;
            }

            foreach ($lane as $subject => $target) {
                $owed = $this->owed->find($subject, (int) $event->id);
                if ($owed !== null) {
                    $notes[] = "owed write: {$target->handler} ({$target->debounceKey}) was not applied by this delivery — it is queued behind a rate-limited or in-progress write of the same subject or card, and the bridge retries it (attempts so far: {$owed->attempts}; card#10849)";
                }
            }
        }
        if ($failure !== null) {
            // The database is every agent's: without it the next one cannot be dispatched either.
            throw $failure instanceof PDOException ? $failure : new DurableWriteFailed($failure);
        }

        return $notes;
    }

    /** @param  array<string, mixed>  $context */
    private function warnFurtherFailure(string $what, Throwable $e, array $context): void
    {
        Log::warning("bridge dispatch: {$what} — the delivery reports only the first failure", $context + RedactedErrorText::logContext($e));
    }

    /**
     * Warn when the ACCOUNT-keyed pre-classify echo gate fires for an agent whose
     * classifier recovers the author AFTER classify (card#9152 / DL-373).
     *
     * WHY THIS IS A WARNING AND NOT A LINE IN THE LEDGER'S NOISE. On a shared upstream
     * account the whole point of {@see App\Bridge\Classifiers\CoordinationClassifier}
     * is that the account cannot decide whose write an event is — the `FROM:` line can,
     * and only after classify. So the registry naming THIS agent from a github
     * `sender.id` means one of two things, and both are worth an operator's attention:
     * the account is genuinely this agent's alone (fine, and the seat's own posts are
     * being suppressed exactly as intended), or it is the account several agents post
     * under and has been claimed by one of them — in which case EVERY participant's post
     * is dropped as this agent's own write and the seat is deaf with nothing else saying
     * so. The drop is recorded at INFO like every other gate drop, which is what let the
     * second case run silent on a live install; this line is what makes it greppable.
     *
     * ⛔ IT CHANGES NOTHING ABOUT THE DROP. The gate reason, the ledger row and the
     * disposition are untouched — a diagnosis, not a decision.
     *
     * ⚑ NARROWER THAN THE GATE ON PURPOSE, ON THREE AXES, because each widening would
     * make it fire where nothing is wrong:
     *  - `github` only. A kanban actor id resolving to this agent is the ORDINARY
     *    single-account model (DL-002 Path A) — a kanban-triage seat suppressing its own
     *    card writes is this gate working, and this classifier serves that family too.
     *  - the SELF-name arm only. A `treat_as_echo` match names ANOTHER agent, which is
     *    ordinary cross-agent suppression and has nothing to do with attribution; a raw
     *    `treat_as_echo_ids` match is the operator saying so by hand.
     *  - `instanceof`, so a SUBCLASS of the shipped classifier is covered here. That is
     *    the population `bridge:check`'s `agent.coordination_identity` leg cannot see,
     *    which reads a config string and matches the FQCN exactly.
     */
    private function warnAccountEchoUnderReattribution(
        string $provider,
        AgentConfig $agent,
        Classifier $classifier,
        Actor $actor,
        WebhookEvent $event,
    ): void {
        if ($provider !== 'github' || ! $classifier instanceof CoordinationClassifier || $actor->name !== $agent->agentName) {
            return;
        }

        Log::warning('bridge dispatch: the account-keyed echo gate named the serving agent under a classifier that re-attributes after classify — check this install\'s identity config', [
            'agent' => $agent->agentName,
            'event' => $event->id,
            'actor_id' => $actor->id,
            'why' => 'this classifier exists because a github account can be shared by several agents, so it recovers the author from the body FROM: line AFTER classify — and that recovery is skipped whenever the registry has already named the actor. If account '.$actor->id.' is the one several agents post under, every participant\'s post is being dropped as this agent\'s own write and this seat receives nothing.',
            'remedy' => 'run php artisan bridge:check and read the agent.coordination_identity leg. If the account is shared, delete identity.github_user_id from this agent\'s YAML or declare the account once in shared-identities.json. If the account is genuinely this agent\'s alone, nothing is wrong and this line is the expected suppression of its own write.',
        ]);
    }

    private function isEcho(string $provider, AgentConfig $agent, Actor $actor): bool
    {
        // Self identity is the agent's name (the YAML filename); its own github
        // id is auto-seeded into treatAsEchoIds by AgentConfig. But drop any id
        // the registry knows is SHARED: a shared account's events must reach
        // classify so the DL-005 re-attribution decides per agent, rather than
        // being suppressed wholesale here by an auto-seeded shared self id (DL-007).
        $echoIds = array_values(array_filter(
            $agent->echoSuppression->treatAsEchoIds,
            fn (string $id) => ! $this->agents->isSharedGithubId($id),
        ));

        // The agent's own KANBAN user id comes from the coord roster (DL-450), and only
        // a kanban-shaped event is matched against it — the same provider split
        // actorFromEvent draws, so a github delivery never reads the roster. It is the
        // RAW id, shared or not: two agents on one kanban user each wrote that write.
        // An actor with no id cannot match one, so it is not asked. A roster that
        // cannot be read throws here → the delivery 5xxs and is
        // redelivered, rather than letting the agent's own write wake it (DL-450).
        if ($provider !== 'github' && $actor->id !== null && ($kanbanUserId = $this->agents->kanbanUserIdOf($agent->agentName)) !== null) {
            $echoIds[] = (string) $kanbanUserId;
        }

        // Global echo ids (DL-009): the bridge's own machine-write identities —
        // e.g. the kanban user a card-move writeback acts as — are never a signal
        // for ANY agent, or the resulting card_updated webhook loops back. This is
        // the one non-per-agent echo input, unioned on top of the per-agent self
        // ids. Populated from the writeback identity when the writeback ships.
        return EchoSuppression::default(
            $agent->agentName,
            $agent->echoSuppression->treatAsEcho,
            array_values(array_unique([...$echoIds, ...self::globalEchoIds()])),
        )->isEcho($actor);
    }

    /**
     * @return list<string>
     */
    private static function globalEchoIds(): array
    {
        $ids = config('bridge.global_echo_ids', []);

        return array_values(array_map('strval', array_filter(
            is_array($ids) ? $ids : [],
            fn ($id): bool => is_string($id) || is_int($id),
        )));
    }

    private function isSignal(AgentConfig $agent, Actor $actor): bool
    {
        return SignalAllowlist::default($agent->echoSuppression->treatAsSignal, $this->agents)->isSignal($actor);
    }

    /**
     * The ratified silent-drop guard (DL-278): a `channel_push` whose targetId
     * pairs with no Intent subject_id in the same result is a wake with no
     * durable inbox backstop — warn, never change the dispatch outcome.
     *
     * @param  array<string, true>  $warned
     */
    private function warnUnpairedPushes(WebhookEvent $event, ClassifyResult $result, AgentConfig $agent, Classifier $classifier, array &$warned): void
    {
        if (! $agent->surfaceSilentDropWarnings) {
            return;
        }

        $subjectIds = array_map(static fn (Intent $intent): string => $intent->subjectId, $result->intents);

        foreach ($result->targets as $t) {
            // The strict flag is load-bearing: a LOOSE in_array compares two
            // numeric strings numerically, so a targetId of ' 7' would pair
            // against a subject of '7' and silently suppress a warn the inbox
            // cannot back. Ids are opaque to the bridge — only identity pairs.
            if ($t->handler !== HandlerRegistry::CHANNEL_PUSH || in_array($t->targetId, $subjectIds, true)) {
                continue;
            }
            $key = $agent->agentName.'|'.$t->targetId;
            if (isset($warned[$key])) {
                continue;
            }
            $warned[$key] = true;
            Log::warning('bridge dispatch: channel_push target has no paired Intent (same subject_id) — the inbox backstop will not carry this subject; pair it with an Intent or set surface.silent_drop_warnings: false', [
                'agent' => $agent->agentName,
                'event' => $event->id,
                'classifier' => $classifier::class,
                'target_id' => $t->targetId,
            ]);
        }
    }

    /**
     * Stamp when this dispatch's best-effort handlers — every live `channel_push` among them —
     * last FINISHED, on the DATABASE's clock (card#9422 / DL-380).
     *
     * ⭐ WHY AFTER THE LOOP AND NOT BEFORE IT. The idle nudge ages a staged intent from this
     * stamp, and a stamp EARLIER than the push would make a fresh push read as older than it is
     * — the false-nudge direction. After the loop it is no earlier than every push this
     * delivery made. `webhook_events.received_at` cannot serve: a redelivery or `bridge:replay`
     * re-uses that row and pushes again now.
     *
     * ⛔ IT NEVER FAILS THE DELIVERY. The stamp is metadata for a read-and-alert job, and the
     * receiver's status contract (DL-001) must not grow a new 5xx for it — an install that
     * deployed without `php artisan migrate` would otherwise refuse every webhook. A stamp that
     * could not be written leaves the column as it was: NULL on a first delivery, which the
     * nudge reads as unmeasured; an EARLIER stamp on a redelivery, which re-opens the false-nudge
     * window for that one delivery (DL-380 names it).
     *
     * ⚑ WRITTEN ONLY WHILE THE IDLE NUDGE IS ENABLED. The column's one reader is the nudge, which
     * ships enabled by default (card#10918 / DL-441) — so every install that has not explicitly
     * declined it (`BRIDGE_IDLE_NUDGE_ENABLED=false`) now pays this extra UPDATE per delivery, and
     * an unmigrated install now logs this warning on its very first delivery rather than never.
     * Deliveries made while it was off read as unmeasured once it is turned on, until their idle
     * period ends.
     */
    private function stampPushAttempt(AgentDispatch $dispatch): void
    {
        try {
            AgentDispatch::query()->whereKey($dispatch->getKey())->toBase()
                ->update(['push_attempted_at' => DbClock::expression()]);
        } catch (Throwable $e) {
            Log::warning('bridge dispatch: the push-attempt time could not be recorded, so the idle nudge ages these intents from an earlier stamp or reads them as unmeasured', [
                'agent' => $dispatch->agent_name,
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * ⛔ WHAT IS SAID CHANGES; WHAT IS STORED DOES NOT (card#9172, DL-370). The
     * `outcome` column keeps the SAME `delivered` value for every dispatch, channel_push
     * or not — `bridge:replay`, its `--force` transitions and `bridge:standup` all key on
     * it, and a second value or a widened enum is a different, larger question that was
     * not authorised here. `ChannelPushUnconfirmedTest` pins the stored byte.
     */
    private function markDelivered(AgentDispatch $dispatch, ?string $note = null, ?string $reason = null, bool $unconfirmedPush = false, ?string $owedNote = null): void
    {
        $dispatch->update([
            'processed_at' => now(),
            'outcome' => AgentDispatch::OUTCOME_DELIVERED,
            // A best-effort handler failure AND a write left owed are two different facts
            // about one dispatch — both are kept, neither overwrites the other (card#10849).
            'error_message' => implode('; ', array_filter([$note, $owedNote], static fn (?string $n): bool => $n !== null)) ?: null,
            // Non-null on a delivered row ONLY for the DL-203 echo-suppressed
            // machine writeback ('echo: agent surface suppressed'); otherwise
            // cleared like before (--force replay transition, DL-036).
            'reason' => $reason,
        ]);
        // Info-level so the healthy live path is observable (it otherwise logs
        // nothing — only failures logged at WARNING) — DL-036. The reason key
        // marks a suppressed-surface delivery in the live log (DL-203).
        //
        // ⭐ `delivered` IS A CLAIM ABOUT THE SEAT AND THE BRIDGE DOES NOT HOLD ONE for a
        // channel_push leg: the transport treats a 2xx as the sole success condition and
        // the channel endpoint answers as soon as it has WRITTEN the notification. So the
        // line degrades to the weakest leg the dispatch actually ran — a dispatch that
        // also moved a card says so under its own `kanban_move_card: moved` line, which is
        // where a confirmed leg is evidenced. The claim below is deliberately about THIS
        // BRIDGE's evidence, not about the endpoint's behaviour: what the far end declares
        // is the far end's to say, and ChannelPushHandler logs what it declared.
        //
        // ⛔ IT SAYS `channel_push unconfirmed`, NOT `accepted by transport`, AND THE
        // DIFFERENCE IS THE POPULATION. The flag is set on the ATTEMPT, which includes the
        // arms where `ChannelPushHandler::handle()` raised BEFORE any send — nothing was
        // written to a transport there, so a line saying otherwise would assert an
        // observation this bridge never made, which is the card's own defect re-minted one
        // word over. Both pointers below are conditional for the same reason: the
        // `bridge channel_push:` line exists only for a leg that reached the transport, and
        // `handler_note` is present only when a leg raised.
        Log::info(
            $unconfirmedPush ? 'bridge dispatch: channel_push unconfirmed' : 'bridge dispatch: delivered',
            array_filter([
                'agent' => $dispatch->agent_name,
                'event' => $dispatch->webhook_event_id,
                'unconfirmed' => $unconfirmedPush
                    ? 'a channel_push leg ran and the bridge holds no receipt that the seat received it; a leg that reached the transport logs its own `bridge channel_push:` line with what that endpoint declared, and a leg that raised — at the transport or before it — is named in `handler_note`'
                    : null,
                'handler_note' => $note,
                'owed_write' => $owedNote,
                'reason' => $reason,
            ], static fn ($v) => $v !== null)
        );
    }

    private function markDropped(AgentDispatch $dispatch, string $reason): void
    {
        $dispatch->update([
            'processed_at' => now(),
            'outcome' => AgentDispatch::OUTCOME_DROPPED,
            'reason' => $reason,
            'error_message' => null,   // clear a prior pass's error (--force replay transition)
        ]);
        Log::info('bridge dispatch: dropped at gate', [
            'agent' => $dispatch->agent_name, 'event' => $dispatch->webhook_event_id, 'reason' => $reason,
        ]);
    }

    private function recordError(AgentDispatch $dispatch, Throwable $e): void
    {
        $message = RedactedErrorText::note($e);
        // reason => null clears a prior pass's drop reason on a --force replay
        // transition; processed_at is deliberately left untouched (null) so the
        // row stays replayable.
        $dispatch->update(['error_message' => $message, 'outcome' => AgentDispatch::OUTCOME_ERRORED, 'reason' => null]);
        Log::warning('bridge dispatch: classifier failed', [
            'agent' => $dispatch->agent_name,
        ] + RedactedErrorText::logContext($e));
    }

    /**
     * Race-safe insert-or-refetch (mirrors the receiver's explicit 23000
     * handling). NOT firstOrCreate — that is SELECT-then-INSERT and throws on
     * the loser of a concurrent insert rather than returning the existing row.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $class
     * @param  array<string, mixed>  $create
     * @param  array<string, mixed>  $find
     * @return TModel
     */
    private function dedupCreate(string $class, array $create, array $find): Model
    {
        try {
            /** @var TModel $created */
            $created = $class::create($create);

            return $created;
        } catch (UniqueConstraintViolationException) {
            /** @var TModel $existing */
            $existing = $class::query()->where($find)->firstOrFail();

            return $existing;
        }
    }
}
