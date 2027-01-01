<?php

namespace App\Bridge\Check;

use App\Bridge\Check\EventConsumers\EventConsumerReconciliation;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\AgentRegistry;
use App\Bridge\Support\ExternalReferenceNormalizer;
use App\Bridge\Support\SharedIdentitiesFile;
use App\Bridge\Tools\BoardToolAgentResolver;
use App\Bridge\Writeback\GitHubRepoReads;
use App\Bridge\Writeback\KanbanClient;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackLeg;

/**
 * The derived model of the install every {@see Check} asserts against (DL-242).
 *
 * `CheckCommand::handle()` conflates two jobs: DERIVING this model and ASSERTING
 * on it. The derivation is interleaved with the assertions — `$configs` accumulates
 * inside the per-agent config loop, `$githubScopeConsumers` inside that same loop's
 * subscription walk, `$writeback` and `$client` later still — and the last consumer
 * reads them near the end of the method. That interleaving is why the method resists
 * ordinary extract-method refactoring, and it is why this type exists.
 *
 * The derivation sites are NAMED, never cited by `handle()` line number — the migration
 * this type exists to serve invalidates offsets every stage. See
 * `docs/CHECK-REGISTRY-PLAN.md` § Stage 2 result.
 *
 * PROPERTIES ARE PUBLIC AND MUTABLE ON PURPOSE, for the duration of the migration
 * only. Plan constraint (c): during stages 1-7 the surviving inline derivation code
 * in `handle()` populates this object, migrated checks read it, and unmigrated code
 * keeps its local variables. Producer and consumer of `$githubScopeConsumers` are
 * necessarily migrated in different stages, so they must communicate through here in
 * the interim. The final stage makes this a builder's product, at which point these
 * become readonly and set once — the target design's "built ONCE, before any check
 * runs."
 *
 * ONE DERIVATION LIVES HERE RATHER THAN IN `handle()`, and the exception is stated so the
 * rule above is not read as broken: {@see self::recordCoordCardFamilies} owns the shape
 * the three coord-card family maps share, because handle() held that shape three times
 * over (card#8305). It is not a check and asserts nothing — it is the FILL of fields this
 * class already documents, in the key form this class already owns. {@see self::recordWritebackLegs}
 * is the same kind of fill, for the same reason: the per-leg maps share that shape, and
 * it keeps the fill out of `handle()`'s measured predicate set (card#12050) — the PROBE
 * that decides which legs a classifier drives stays in `handle()`.
 *
 * FIELDS ARE ADDED PER STAGE, as the checks that read them migrate. Each one is a
 * derivation some migrating check was MEASURED to need, never a guess at what checks
 * will want — which is why this paragraph states the rule and carries no count of the
 * fields below: a count here is a second copy of the field list, and it drifts on the
 * first stage that adds one.
 */
final class CheckContext
{
    /**
     * `$agentScopeCoverage` — which agents never reached the scope maps below, and
     * therefore whether an absence in any of them is evidence (card#5698). READ IT BEFORE
     * CONCLUDING ANYTHING FROM A SCOPE BEING ABSENT: the maps are accumulated only by agents
     * that got past both of `CheckCommand`'s per-agent aborts, so on a run where one did
     * not, "no agent enables this" and "the agent that does was never read" are the same
     * value.
     *
     * CONSTRUCTOR-PROMOTED, as `$githubRepoReads` is, only because PHP cannot default a
     * plain property to an object. Non-nullable is the point: an empty ledger MEANS complete, so a
     * hand-built context is complete by default and no consumer has to decide what a null
     * would have meant — the ambiguity this whole type exists to remove.
     *
     * `$githubRepoReads` — GitHub's answer about each repo, shared by the checks of one run so
     * that each repo is asked for once per token.
     */
    public function __construct(
        public AgentScopeCoverage $agentScopeCoverage = new AgentScopeCoverage,
        public readonly GitHubRepoReads $githubRepoReads = new GitHubRepoReads,
    ) {}

    /**
     * Every agent YAML that parsed. A config that threw on load is reported and
     * skipped, so absence here is not silence.
     *
     * POPULATED AFTER THE PER-AGENT LOOP FINISHES, because that loop is what
     * accumulates it. A check running INSIDE that loop (slot
     * {@see CheckSlot::AgentConfig}) therefore sees this EMPTY, not partial — read it
     * only from a slot that runs later. This is constraint (c)'s interleaving in its
     * sharpest form: the trap is not a missing value, it is a plausible wrong one.
     *
     * @var list<AgentConfig>
     */
    public array $configs = [];

    /**
     * github scope (repo full_name) => the agents subscribed to it and the top-level
     * event types each classifier CONSUMES. Multiple agents can subscribe one scope
     * (the bridge dispatches to all of them), so this is a list per scope and the
     * consumed set is their union (card#4183 / DL-196).
     *
     * ACCUMULATED *DURING* THE PER-AGENT LOOP, NOT AFTER IT — one of the fields
     * here whose trap is PARTIAL rather than EMPTY ({@see self::$writebackEmittingScopes},
     * {@see self::$coordCardCreateScopes}, {@see self::$coordCardMoveScopes} and
     * {@see self::$coordCardRelaneScopes} are the others; the two groups are separated
     * below). {@see self::$configs} is assigned once the loop has finished, so a check
     * reading it too early sees nothing at all; this one grows an entry per agent, so a
     * check reading it from a slot INSIDE the loop would see the agents processed so far
     * and report confidently on a roster that is still being read. It is safe only from a
     * slot that runs after the loop — {@see CheckSlot::EventConsumer} does.
     *
     * AND EVEN THEN IT MAY BE SHORT: an aborted agent contributes nothing here, so consult
     * {@see self::$agentScopeCoverage} before reading an absence as an answer.
     *
     * `declared` IS TRI-STATE: true = declares, false = does not implement the interface,
     * NULL = implements it but the declaration could not be read (card#5698). `null` is
     * never a synonym for `false` here — see `CheckCommand`'s producing comment.
     *
     * @var array<string, list<array{agent: string, class: string, consumed: list<string>, declared: ?bool}>>
     */
    public array $githubScopeConsumers = [];

    /**
     * The observed-vs-consumed reconciliation of {@see self::$githubScopeConsumers},
     * derived ONCE per run and read by two renderers (DL-249 stage 9).
     *
     * DERIVATION, NOT ASSERTION, and here for the same reason {@see self::$registry} is:
     * `EventFollowsConsumerCheck` renders it as prose and the `--format=json` document
     * emits it as data, so a check deriving its own would be the second derivation
     * card#5229 rules out — and would re-run the per-scope query behind the other
     * renderer's back.
     *
     * NULL MEANS THE DERIVATION NEVER RAN, which `CheckCommand::handle()` cannot produce
     * — it publishes this unconditionally, before the {@see CheckSlot::EventConsumer}
     * slot. It is reachable only from a hand-built context, and the check treats it as
     * nothing to report rather than as an empty (clean) reconciliation: the two are not
     * the same claim, which is the distinction
     * {@see EventConsumerReconciliation::$error} draws one level down.
     */
    public ?EventConsumerReconciliation $eventConsumers = null;

    /**
     * github scopes (repo full_names) covered by SOME agent running a
     * writeback-emitting classifier (#2162). A writeback.json mapping for a scope
     * absent here is inert — no classifier drives it.
     *
     * ACCUMULATED *DURING* THE PER-AGENT LOOP, like {@see self::$githubScopeConsumers} —
     * a check reading it from a slot inside the loop sees a PARTIAL map, not an empty
     * one, and would report a mapping orphaned on the strength of a roster still being
     * read. (This paragraph said "populated after the loop finishes" until DL-242 stage
     * 7a: false since the field was added, and invisible because no check has ever read
     * it from inside the loop.)
     *
     * AND EVEN AFTER THE LOOP IT MAY BE SHORT: an aborted agent contributes nothing here,
     * so consult {@see self::$agentScopeCoverage} before reading an absence as an answer.
     *
     * @var array<string, true>
     */
    public array $writebackEmittingScopes = [];

    /**
     * Per writeback LEG, the github scopes some agent covers with a classifier that DRIVES
     * that leg (card#12050) — keyed by {@see WritebackLeg} value, then scope. Narrower than
     * {@see self::$writebackEmittingScopes}: a scope present there and absent here for a leg
     * has a writeback-emitting classifier subscribed, just not one that drives this leg, so a
     * mapping configuring the leg is inert on it.
     *
     * Same accumulation timing and the same two traps as {@see self::$writebackEmittingScopes}
     * (PARTIAL, not empty, inside the per-agent loop; short by any aborted agent — consult
     * {@see self::$agentScopeCoverage}).
     *
     * @var array<string, array<string, true>>
     */
    public array $writebackLegScopes = [];

    /**
     * github scope => the classifier FQCNs subscribed to it that implement the bare
     * `App\Bridge\Contracts\EmitsWritebackReactions` marker and NO leg marker
     * (card#12050). Such a classifier emits writeback reactions without saying which leg, so
     * a leg absent from {@see self::$writebackLegScopes} on its scope is UNDETERMINED, not
     * orphaned: it may be the driver.
     *
     * Same timing and traps as the map above.
     *
     * @var array<string, list<string>>
     */
    public array $writebackUndeclaredLegClassifiers = [];

    /**
     * github scopes where an agent enables the coord-card-create family (card#8292) —
     * gate 1 of the DL-198 real-time coord-issue → card create, exactly as
     * {@see self::$coordCardMoveScopes} is for the DL-200 close/reopen move. Gate 2 is
     * the mapping's `create_coord_cards`; with the family off the classifier never even
     * reaches that gate, so an install carrying only gate 2 creates nothing at all.
     *
     * SEPARATE FROM the two maps below for the reason stated on the relane one: the three
     * families are independently enabled, and one map would make each family's finding
     * speak for another's absence.
     *
     * Same accumulation timing and the same two traps as its siblings (PARTIAL, not empty,
     * inside the per-agent loop; short by any aborted agent — consult
     * {@see self::$agentScopeCoverage}).
     *
     * @var array<string, true>
     */
    public array $coordCardCreateScopes = [];

    /**
     * github scopes where an agent enables the coord-card-move family — gate 1 of the
     * DL-204 move leg (gate 2 is the mapping's `move_coord_cards`). Scopes the
     * fleet-default nudges to where the leg can actually fire.
     *
     * ACCUMULATED *DURING* THE PER-AGENT LOOP (see above) — same partial-not-empty trap,
     * and the same correction. It carries the abort trap too: consult
     * {@see self::$agentScopeCoverage} before reading an absence as an answer.
     *
     * IT IS ALSO THE MAP AN ABORT COSTS MOST NEEDLESSLY, which is a finding and not a
     * design note: the derivation behind it is a RAW-CONFIG family membership test that
     * needs no classifier, yet it sits below the classifier-resolution abort, so a parsed
     * config whose classifier is missing withholds an answer this command already holds.
     * Hoisting it above that abort is tracked on card#5698 and deliberately not done here —
     * it changes what the map MEANS for an agent that cannot classify at all.
     *
     * @var array<string, true>
     */
    public array $coordCardMoveScopes = [];

    /**
     * github scopes where an agent enables the coord-card-relane family (card#6393) —
     * gate 1 of the label-driven lane move, exactly as {@see self::$coordCardMoveScopes}
     * is for the DL-204 close/reopen move. Gate 2 is the mapping's `move_coord_cards`
     * PLUS a configured `coord_card_lane_stage_ids`; with either missing the classifier
     * emits nothing at all, which is a silence no other leg reports.
     *
     * SEPARATE FROM the create and move maps rather than folded into them, because the
     * three families are independently enabled: an install can run any of them without the
     * others, and one map would make each family's advisory speak for another's absence.
     *
     * Same accumulation timing and the same two traps as the sibling above (PARTIAL, not
     * empty, inside the per-agent loop; short by any aborted agent — consult
     * {@see self::$agentScopeCoverage}).
     *
     * @var array<string, true>
     */
    public array $coordCardRelaneScopes = [];

    /**
     * Every SPELLING each github scope was subscribed with, keyed by its canonical form
     * (card#7124 review). The four maps above are keyed by identity so they cannot report
     * a working install as ORPHANED; this is what keeps that canonicalization from
     * ANSWERING FOR the dispatcher, which does not share it.
     *
     * ⛔ THE DISPATCHER MATCHES A SUBSCRIPTION BY EXACT SPELLING.
     * `SubscriptionRegistry::subscribedTo` (NAMED, not `{@see}`-linked — pint's docblock
     * fixer turns a fully-qualified `{@see}` into a real import, and this class does not
     * otherwise use it) compares
     * `$sub->scopeId === $scopeId` raw against the delivery's scope, so an agent
     * subscribed as `pupfuzz/x` receives NOTHING for a delivery spelled `PupFuzz/x`. An
     * identity-match at this layer therefore does NOT imply a dispatch-layer match, and a
     * check that silently canonicalized both sides would certify that install healthy
     * while every delivery on it reaches no agent at all — the DL-265 shape (a leg that
     * examined nothing stops reporting `ok`), re-minted by the fix meant to close a
     * silent-failure class.
     *
     * ACCUMULATED UNCONDITIONALLY for every github subscription of every agent that
     * parsed — the dispatch consequence is classifier-independent, so it must not inherit
     * the writeback-emitting / family gates the four maps above carry. It carries the
     * same abort trap as they do: an agent that never parsed contributes no spelling.
     *
     * @var array<string, list<string>>
     */
    public array $githubScopeSpellings = [];

    /**
     * The key form of the four github scope maps above, and the form to look one up
     * with (DL-293).
     *
     * BOTH SIDES OF THAT COMPARE ARE OPERATOR-WRITTEN AND NAME THE SAME THING: the key is
     * an agent YAML's `subscriptions[].scope_id`, and every consumer asks with a
     * `writeback.json` mapping key. GitHub `owner/repo` is case-insensitive, so two
     * spellings of one repo are one repo — and a raw compare here does not report a
     * mismatch, it reports the mapping as ORPHANED (inert), which is a config accusation
     * against an install that is working.
     *
     * The canonicalization is {@see WritebackConfig::mappingFor}'s, so a scope map and the
     * writeback config cannot disagree about which repo a string names. A value that
     * canonicalizes to nothing keeps its raw form — it is no scope's id, so it matches
     * nothing either way, and the map key stays a string.
     */
    public static function canonicalScope(string $scopeId): string
    {
        return (new ExternalReferenceNormalizer)->canonicalizeSource($scopeId) ?? $scopeId;
    }

    /**
     * The github scopes $cfg subscribes to, in the key form above — the walk every scope
     * map keyed by identity is filled by.
     *
     * ⛔ NOT THE SPELLINGS. {@see self::$githubScopeSpellings} needs the RAW
     * `subscriptions[].scope_id` and is deliberately not built on this: the whole point of
     * that map is that the dispatcher does NOT share this canonicalization, so a walk that
     * canonicalized on the way in could not report a split.
     *
     * @return list<string>
     */
    public static function githubScopes(AgentConfig $cfg): array
    {
        $scopes = [];
        foreach ($cfg->subscriptions as $sub) {
            if ($sub->provider === 'github') {
                $scopes[] = self::canonicalScope($sub->scopeId);
            }
        }

        return $scopes;
    }

    /**
     * Record every coord-card family $cfg enables, against every github scope it
     * subscribes to — the ONE owner of the three maps' derivation (card#8305).
     *
     * THE DERIVATION IS HERE AND NOT IN `CheckCommand::handle()`, against this class's
     * general rule that handle() populates it: what was hoisted is not a check, it is the
     * SHAPE those three maps share. handle() held it three times over — the raw-config
     * family test, the subscription walk, the provider filter and the DL-293 key form,
     * byte-near-identical and differing only in a string and a field — and the third copy
     * is what made a fourth leg easy to forget: the create family shipped with only one of
     * its two `bridge:check` legs (card#8305 half 1). Three copies of one shape is where
     * the primitive belongs beside the fields it fills, not at the one call site.
     *
     * WHAT REMAINS BELOW IS THE FAMILY ↔ MAP BINDING, WHICH IS DATA AND NOT DUPLICATION.
     * The three maps are separate on purpose ({@see self::$coordCardRelaneScopes}) — the
     * families are independently enabled, and one map keyed by family would still need
     * three consumers to name three keys while making each family's finding able to speak
     * for another's absence.
     *
     * THE MEMBERSHIP TEST IS RAW CONFIG, NEVER THE RESOLVED FAMILY LIST, and that IS the
     * resolved answer for all three: none of them is in `DEFAULT_FAMILIES`, so an unset
     * `families` defaults to [coord-message] and can never contain one.
     */
    public function recordCoordCardFamilies(AgentConfig $cfg): void
    {
        // `+=` is the accumulate the three inline blocks performed, spelled as the union it
        // is: a key another agent already contributed keeps its value, and `true` is the
        // only value any of these maps ever holds.
        $this->coordCardCreateScopes += self::familyScopes($cfg, 'coord-card-create');
        $this->coordCardMoveScopes += self::familyScopes($cfg, 'coord-card-move');
        $this->coordCardRelaneScopes += self::familyScopes($cfg, 'coord-card-relane');
    }

    /**
     * Record which writeback legs $cfg's classifier drives, against every github scope it
     * subscribes to (card#12050). Called only for a classifier the out-of-process probe
     * found implementing `App\Bridge\Contracts\EmitsWritebackReactions`; `$legs`
     * is that classifier's {@see WritebackLeg::drivenBy()}, probed by the caller. An empty
     * `$legs` is the bare marker, recorded by class so a finding can name it.
     *
     * @param  list<WritebackLeg>  $legs
     */
    public function recordWritebackLegs(AgentConfig $cfg, array $legs): void
    {
        foreach (self::githubScopes($cfg) as $scope) {
            foreach ($legs as $leg) {
                $this->writebackLegScopes[$leg->value][$scope] = true;
            }
            if ($legs === []) {
                $this->writebackUndeclaredLegClassifiers[$scope][] = $cfg->classifierClass;
            }
        }
    }

    /**
     * $cfg's github scopes as a scope map, or an empty one where it does not enable
     * $family.
     *
     * @return array<string, true>
     */
    private static function familyScopes(AgentConfig $cfg, string $family): array
    {
        if (! in_array($family, $cfg->classifierConfig->strings('families'), true)) {
            return [];
        }

        return array_fill_keys(self::githubScopes($cfg), true);
    }

    /**
     * Every `<name>.yml` the config-dir scan SAW, whether or not it parsed.
     *
     * DELIBERATELY NOT THE NAMES OF {@see self::$configs}: a malformed YAML is here and
     * absent there, because the scan records the name before the load is attempted. The
     * difference is the whole point — a leg asking "does this name have a config file"
     * must say yes for an agent whose file exists and is broken, since a different leg
     * already reported the parse failure and the fix is not "create the file".
     *
     * POPULATED AFTER THE PER-AGENT LOOP FINISHES, with the same trap as
     * {@see self::$configs}: a check reading it from inside that loop sees it EMPTY.
     *
     * @var list<string>
     */
    public array $agentNames = [];

    /**
     * The configured config dir, or null when it is unset / not a string — the state in
     * which no path under it can be formed at all.
     *
     * NULL IS NOT "the dir is missing or unusable": a non-existent or insecure directory
     * is reported by its own leg and still arrives here as a string. This field answers
     * only whether a path can be BUILT, which is the question the legs reading it ask.
     */
    public ?string $configDir = null;

    /**
     * Whether THE SCAN of the config dir actually happened this run — true when the dir was
     * read, false when it was not, and null until the scan has had its chance to say.
     *
     * ⛔ IT IS PUBLISHED BY THE SCAN AND MUST NOT BE RE-DERIVED, and the reason is measured
     * rather than defensive. A directory at mode `0400` passes `is_dir()` AND `is_readable()`
     * and then globs EMPTY, because listing a directory's contents needs the EXECUTE
     * (search) bit, not the read bit — so any check re-deriving "was the dir read" from
     * `is_readable` alone concludes YES on exactly the shape where the answer is NO, and
     * then reads the empty result as "this install has no agent configs". That is the
     * confidently-false claim the not-run reason beside it already exists to avoid; both now
     * read this one field.
     *
     * ⚠ THE ROOT BEHAVIOUR IS INFERRED, NOT MEASURED. `CAP_DAC_READ_SEARCH` bypasses the
     * directory search permission, so a root run should read `true` on a dir an unprivileged
     * run cannot traverse. That was not executed here, and the test covering the arm is
     * skipped as root, so CI does not measure it either.
     */
    public ?bool $configDirScanned = null;

    /**
     * The agent roster built from every config that parsed, or null when there was
     * nothing to build one from.
     *
     * BUILT ONCE, IN `CheckCommand`, AND SHARED. {@see AgentRegistry} finds and
     * LOGS identity collisions at CONSTRUCTION — its `collisions()` accessor
     * only returns what the build already accumulated — so every check that needs a
     * roster must read this one instance. Two checks each constructing their own would
     * re-log every collision on a colliding install: a behavior change invisible to the
     * command's output, and therefore invisible to the golden contract that guards this
     * migration.
     */
    public ?AgentRegistry $registry = null;

    /**
     * The one read of `shared-identities.json` this run performed — its STATE, and the
     * identities when it parsed. Null means the derivation never ran: a hand-built
     * context, or an install with no config dir to form the path under.
     *
     * POPULATED AFTER THE PER-AGENT LOOP, with the same trap as {@see self::$configs} —
     * a check reading it from a slot inside that loop sees null and would report the
     * file absent on an install that has one.
     *
     * READ ONCE AND SHARED, for the same reason {@see self::$registry} is BUILT once:
     * `AgentRegistry::readSharedIdentities()` LOGS — a permissions fault, a non-object,
     * and one line per wrongly-shaped entry — so a second reader duplicates every one of
     * those warnings, and stdout is identical either way, which is exactly the kind of
     * behavior change this migration's output contract cannot see (card#5546).
     *
     * IT CARRIES THE STATE AND NOT A BARE LIST because the loader is fail-soft: absent,
     * unreadable and malformed all answer the empty list, and DL-259 requires the
     * preflight to pronounce four different verdicts over them.
     */
    public ?SharedIdentitiesFile $sharedIdentities = null;

    /**
     * The validated secret dir, or null when it is unset / not absolute — the state in
     * which the token-path legs cannot form a path to check at all.
     *
     * ONE NULLABLE FIELD, NOT A BOOL + STRING PAIR: `handle()` carries both a
     * `$secretDir` and a `$hasSecretDir` derived from it, and two fields that can
     * disagree is a state no check should have to reason about.
     */
    public ?string $secretDir = null;

    /**
     * Parsed writeback.json, or null when the file is absent (⇒ writeback off) — or present and
     * not loaded, which {@see $writebackUnread} says.
     */
    public ?WritebackConfig $writeback = null;

    /**
     * True when writeback.json is present and did not load: the one state in which a null
     * {@see $writeback} does NOT mean writeback is off, so a leg asking "is writeback on?" must
     * not read it as no (card#11201).
     */
    public bool $writebackUnread = false;

    /**
     * The writeback kanban client, or null when it could not be constructed (no
     * token / no base URL). Null is the half-configured install, which is exactly
     * where the config-only checks matter most — they must not be gated on it.
     */
    public ?KanbanClient $client = null;

    /**
     * The agents whose `board_tools` block is ENABLED — the subset the whole board-tools
     * plane below the suppression scan is bounded by, and the set the event-consumer
     * reconciliation reads to decide whether `CiAwaitGate` consumes its
     * events (DL-460), which is why `CheckCommand` derives it before that reconciliation.
     *
     * NOT THE SUBSET THE SUPPRESSION SCAN READS: a block that could not satisfy itself is
     * `enabled === false`, so it is absent here and its own check reads
     * {@see self::$configs} instead. Empty is a meaningful value, not a missing one —
     * `--probe-tools` reports "nothing to probe" from it.
     *
     * @var list<AgentConfig>
     */
    public array $boardToolsEnabled = [];

    /**
     * The board-tools bearer index, or null when no agent has the block enabled (the
     * state in which `CheckCommand` does not build one).
     *
     * BUILT ONCE, IN `CheckCommand`, AND SHARED, for the same reason
     * {@see self::$registry} is: {@see BoardToolAgentResolver} READS every enabled HTTP
     * agent's token file and LOGS each collision at CONSTRUCTION, and its `problems()`
     * accessor only returns what the build accumulated. A check constructing its own
     * would re-read those secrets and re-log every collision — invisible to this
     * migration's output contract, which is exactly why it is recorded here.
     */
    public ?BoardToolAgentResolver $boardToolsResolver = null;

    /**
     * The kanban client the board-STATE legs read boards with, or null when it could not
     * be constructed.
     *
     * A SECOND CONSTRUCTION, DELIBERATELY NOT {@see self::$client}. The two are built from
     * the same factory but under DIFFERENT guards — that one inside the `writeback.json`
     * envelope (mappings present), this one inside the board-tools envelope (some agent
     * enabled) — and each guard's failure prints its own diagnosis and skips its own legs.
     * Collapsing them onto one field would make an install with writeback off and board
     * tools on (or the reverse) construct a client where it constructs none today, and
     * would make one failure message stand for two causes.
     */
    public ?KanbanClient $boardToolsClient = null;

    /**
     * Agent name => its ssh setup is INCOMPLETE or could not be verified, read back off
     * the {@see CheckSlot::BoardToolsSsh} findings' severities. Absent ⇒ verified, or
     * that slot never ran for the agent.
     *
     * THE FIRST FIELD HERE THAT IS NOT A FACT ABOUT THE INSTALL — it is a fact about what
     * another check REPORTED, so it exists only after that slot has run and it changes
     * meaning if that slot's severities are re-assigned — which DL-251 did, moving both of
     * the pinned-line leg's `warn`s to `unvalidated`; the predicate that reads this widened
     * in the same commit. Every other field is derived from config, the filesystem or a board
     * read, and is therefore true independently of the registry. The cost is a real
     * coupling: the DL-225 advisory that reads this is downstream of another check's
     * SEVERITY vocabulary, not of the install, and `CheckCommand` narrows that coupling
     * to one check id rather than the whole slot (see its readback).
     *
     * @var array<string, true>
     */
    public array $sshSetupIncomplete = [];

    /**
     * The agents this run reported as having a LOST `board_tools` block (card#8973 /
     * DL-360), in the order the leg reported them.
     *
     * THE SECOND FIELD HERE THAT IS A FACT ABOUT WHAT ANOTHER CHECK REPORTED rather than
     * about the install — {@see self::$sshSetupIncomplete} is the first — and it carries the
     * same coupling: it exists only after {@see CheckSlot::BoardToolsLost} has run, and it
     * changes meaning if that leg's verdicts move.
     *
     * ⚑ IT IS A CONTEXT FIELD RATHER THAN A BY-ID READBACK, WHICH REVERSES
     * {@see NextSteps}' OWN RULE, and the reversal is stated where the rule is stated rather
     * than left to be discovered. `NextSteps::severitiesById()` skips every result whose
     * `agent` is null, and a run-once {@see Check} always has a null agent
     * ({@see CheckResult::$agent}) — so the by-id route cannot carry a per-agent fact out of
     * a run-once leg at all. The seat is named in the leg's PROSE and nowhere in its
     * structure; this field is how the name reaches the consumer.
     *
     * @var list<string>
     */
    public array $boardToolsLost = [];

    /**
     * The github scopes this run READ THE REPO'S HOOK LIST FOR and found no webhook
     * delivering to this install's receiver, each with the agents that subscribe it, in the
     * order the leg reported them (card#9150).
     *
     * THE THIRD FIELD HERE THAT IS A FACT ABOUT WHAT ANOTHER CHECK REPORTED rather than about
     * the install ({@see self::$sshSetupIncomplete} and {@see self::$boardToolsLost} are the
     * others), and it is a context field for the same reason the second one is: the scope and
     * the agents live in the finding's PROSE and nowhere in its structure, and
     * `NextSteps::severitiesById()` skips every result whose `agent` is null — which a
     * run-once {@see Check}'s always is. This field is how the names reach the consumer.
     *
     * ⛔ IT CARRIES ONLY THE MEASURED-ABSENT POPULATION, never the could-not-look one, and
     * that bound is the whole card: an entry here becomes a NEXT STEPS instruction, and issuing
     * one against a repo whose hooks this run never enumerated would send an operator to
     * re-create a hook that is already there.
     *
     * ⚑ EACH ENTRY CARRIES ITS OWN `state` SINCE card#9717, because the measured absence has two
     * causes and the second needs a question answered first — a repo with no hooks at all, and a
     * repo whose hooks are all somebody else's — and the leg that COUNTED them decides which. The block renders the
     * published state rather than re-deriving it from a number a second time.
     *
     * @var list<array{scope: string, agents: list<string>, state: NextStepState}>
     */
    public array $githubWebhooksMissing = [];

    /**
     * The github scopes whose own delivery record this run READ and found silent past what that record calls
     * routine — none recorded at all, or none within the threshold derived from the scope's own delivery gaps — each
     * with the agents that subscribe it, in the order the leg reported them (DL-382).
     *
     * A context field for {@see self::$githubWebhooksMissing}'s reason: the scope and the agents live in the finding's
     * prose, and the NEXT STEPS block cannot read a run-once check's result by agent.
     *
     * ⛔ ONLY THE LOUD POPULATION, and never a record this run could not read or could not derive a threshold from
     * while the silence is inside the floor: an entry here becomes an instruction to go and look at a repo's webhook.
     *
     * @var list<array{scope: string, agents: list<string>}>
     */
    public array $githubDeliverySilent = [];

    /**
     * The github scopes this run can see, in first-seen order, each with the agents that subscribe it.
     *
     * ONE WALK FOR BOTH github SUBSCRIPTION LEGS — the hook-list leg and the delivery-history leg ask about the same
     * population and must not be able to disagree about which scopes it holds.
     *
     * ⚠ ITS POPULATION IS THE AGENTS WHOSE YAML PARSED AND WHOSE CLASSIFIER RESOLVED ({@see self::$configs}) —
     * narrower than the agents on disk. An agent that did not get that far has its own `fail` line and is recorded in
     * {@see self::$agentScopeCoverage}; what a leg must not do is read its absence as "nobody subscribes that repo".
     *
     * THE SCOPE IS THE RAW SPELLING, never a canonicalized one: the receiver URL is composed from it byte for byte, the
     * receiver records a delivery under it byte for byte, and the dispatcher matches a subscription against it byte for
     * byte ({@see self::$githubScopeSpellings}). Two agents spelling one repo differently therefore ask two questions,
     * which is correct — they registered two URLs, and GitHub would hold two hooks.
     *
     * ⚠ WHAT THAT DOES *NOT* BUY, stated because the obvious assumption is wrong: nothing here reports the SPLIT
     * ITSELF. `WritebackMappingConfigCheck` carries the card#7124 `SPELLING SPLIT` leg, and its comparand is a
     * `writeback.json` MAPPING KEY — so on an install with no writeback config (a pure coordination agent is the
     * ordinary case) two agents spelling one repo differently produce independent verdicts and no line anywhere saying
     * they are one repo.
     *
     * @return array<string, list<string>>
     */
    public function githubSubscriptionsByScope(): array
    {
        $scopes = [];
        foreach ($this->configs as $cfg) {
            foreach ($cfg->subscriptions as $sub) {
                if ($sub->provider !== 'github') {
                    continue;
                }
                $existing = $scopes[$sub->scopeId] ?? [];
                if (! in_array($cfg->agentName, $existing, true)) {
                    $existing[] = $cfg->agentName;
                }
                $scopes[$sub->scopeId] = $existing;
            }
        }

        return $scopes;
    }
}
