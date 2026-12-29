<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\BoardToolsHttpProbeCheck;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Tools\ScopeHeaderSpelling;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsNoLiveControlByte;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/**
 * The opt-in `--probe-tools` HTTP live probe (DL-217), migrated in DL-242 stage 7b.
 *
 * THE GOLDEN CORPUS REACHES EXACTLY ONE LINE OF THIS CHECK — the "nothing to probe" warn,
 * from an install with no enabled block (card#5552 measured that the corpus's one
 * HTTP-enabled board-tools install dies at agent-config load, so nothing downstream of the
 * enabled subset is rendered anywhere). Every certify arm below therefore has this file as
 * its ONLY proof, which is also why each asserts the SEVERITY: this probe is the one
 * board-tools leg that FAILS rather than warns, and that split is the whole reason it is
 * opt-in.
 *
 * THE TRANSPORT SKIP IS ASSERTED AS A CONTINUE, NOT A RETURN. An ssh agent cannot be
 * certified over the HTTP door, and the inline code this replaced named that instead of
 * skipping silently (F6, card 4952) — but it must also keep probing the agents AFTER it.
 * A test with one ssh agent passes either way; the ordered two-agent case below is what
 * distinguishes them.
 */
class BoardToolsHttpProbeCheckTest extends TestCase
{
    private const HOSTS_RECIPE = 'use the /etc/hosts recipe: pin the bridge\'s own host name to loopback (`127.0.0.1 <bridge-hostname>`) and use https://<bridge-hostname>/agent-tools/call here and in BRIDGE_TOOLS_ENDPOINT; or use the loopback-port vhost, which changes no name lookup (docs/board-tools.md § Same-box enablement, step 1)';

    use AssertsNoLiveControlByte;
    use MaterializesChecks;

    private const ENDPOINT = 'https://bridge.test/agent-tools/call';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/bt-http-probe-'.uniqid();
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** Not requested ⇒ silent, and it must not reach the network to decide that. */
    public function test_without_the_flag_it_is_silent(): void
    {
        Http::fake();

        $ctx = new CheckContext;
        $ctx->boardToolsEnabled = [$this->httpAgent('prod-agent')];

        $this->assertSame([], $this->findingsOf((new BoardToolsHttpProbeCheck(null)), $ctx));
        Http::assertNothingSent();
    }

    public function test_the_flag_with_no_enabled_agent_warns_and_certifies_nothing(): void
    {
        Http::fake();

        $findings = $this->findingsFor([]);

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Warn, $findings[0]->severity);
        $this->assertSame('board_tools probe: --probe-tools was given but no agent has an enabled board_tools block — nothing to probe.', $findings[0]->message);
        Http::assertNothingSent();
    }

    public function test_a_successful_round_trip_reports_the_scoped_window(): void
    {
        $this->fakeResult(['board_id' => 10, 'board_observed' => true, 'configured_board_id' => 10, 'swimlane_id' => 4, 'cards_by_stage' => ['backlog' => [], 'doing' => []]]);

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Ok, $findings[0]->severity);
        $this->assertStringContainsString('board_tools probe: agent prod-agent: '.self::ENDPOINT.' → 200; window scoped to board 10 / swimlane 4 (2 stage group(s)).', $findings[0]->message);
        // card#7325: the line says WHICH spelling answered, so a healthy probe is a
        // reading of this responder's version too, not only of its identity.
        $this->assertStringContainsString('Header spelling: `configured_board_id`', $findings[0]->message);
        $this->assertStringNotContainsString('Header spelling: LEGACY', $findings[0]->message);
    }

    public function test_a_missing_cards_by_stage_counts_zero_groups(): void
    {
        $this->fakeResult(['configured_board_id' => 10, 'swimlane_id' => 4]);

        $this->assertStringContainsString('(0 stage group(s))', $this->findingsFor([$this->httpAgent('prod-agent')])[0]->message);
    }

    public function test_an_identity_mismatch_fails(): void
    {
        $this->fakeResult(['configured_board_id' => 99, 'swimlane_id' => 4]);

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('IDENTITY MISMATCH — board_my_cards answered for board=99 swimlane=4, but this agent is configured for board 10 / swimlane 4', $findings[0]->summary);
        // The responder DID identify itself, as somebody else — so the credential cause
        // and the token-path remediation are the right ones HERE. The presence witness
        // for the split in `test_an_absent_scope_header_fails_as_a_mismatch`: without it,
        // collapsing both branches onto the absent wording would go green there.
        $this->assertStringContainsString("resolved to a DIFFERENT agent's window", $findings[0]->message);
        $this->assertStringContainsString('mis-pinned bearer at '.$this->dir.'/prod-agent', $findings[0]->message);
        $this->assertStringStartsWith('make sure that this install answers the endpoint and not another one on the machine', (string) $findings[0]->remedy);
        $this->assertStringEndsWith(ScopeHeaderSpelling::Configured->note(), (string) $findings[0]->detail);
    }

    /**
     * ⛔ THE HEADER IS THE IDENTITY ECHO, THE ROWS ARE NOT (DL-302). Since the tool
     * reports the board its ROWS are on, a window holding a foreign row answers
     * `board_id: 20` while still being THIS agent's window — and this probe certifies
     * bearer→agent resolution, so it must stay OK. Failing here would turn a board-state
     * observation into a check that rejects, which is a gated behaviour change and not
     * this leg's question.
     */
    public function test_an_observed_row_board_that_differs_from_config_is_not_an_isolation_failure(): void
    {
        $this->fakeResult(['board_id' => 20, 'board_observed' => true, 'configured_board_id' => 10, 'swimlane_id' => 4]);

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Ok, $findings[0]->severity);
        $this->assertStringContainsString('window scoped to board 10 / swimlane 4', $findings[0]->message);
    }

    /**
     * An EMPTY window observes no board at all, so `board_id` is null there. Reading the
     * header off that key would fail every agent with no cards — the regression this
     * check would have shipped if the probe had not moved to `configured_board_id`.
     */
    public function test_an_unobserved_board_still_certifies_from_the_header(): void
    {
        $this->fakeResult(['board_id' => null, 'board_observed' => false, 'configured_board_id' => 10, 'swimlane_id' => 4, 'cards_by_stage' => []]);

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Ok, $findings[0]->severity);
    }

    /**
     * The VERSION-SKEW tolerance on the HTTP leg. `--probe-tools` POSTs to an
     * operator-supplied vhost, and this repo's per-agent installation model (CLAUDE.md
     * rule 7) puts prod and dev installs on ONE box at independent versions, both behind
     * the loopback gate — so the endpoint can be served by a bridge predating DL-302,
     * which answers the header under the old `board_id` spelling with no
     * `configured_board_id` at all. Read strictly, that responder would be reported as an
     * IDENTITY MISMATCH for a version difference — a specific WRONG cause. Its ssh twin
     * (`SshTransportProbeTest::test_live_probe_accepts_a_responder_predating_the_header_rename`)
     * covers the same tolerance on the leg that crosses a HOST. ⛔ Neither is deleted on
     * the strength of a reading of THIS repo: both tolerate a REMOTE responder, and
     * card#7325 (DL-304) owns the removal condition and the measurement it waits on.
     *
     * ⚠ AND THE TOLERANCE IS NAMED IN THE OUTPUT, not silently applied. The value
     * compared here came from a key that on a current responder carries a row
     * OBSERVATION, so the finding says so — an ok line that hid it would leave the one
     * observable the removal condition is read off invisible on the leg that produces it.
     */
    public function test_a_responder_predating_the_header_rename_is_read_under_the_old_key(): void
    {
        $this->fakeResult(['board_id' => 10, 'swimlane_id' => 4, 'cards_by_stage' => []]);

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Ok, $findings[0]->severity);
        $this->assertStringContainsString('window scoped to board 10 / swimlane 4', $findings[0]->message);
        $this->assertStringContainsString('Header spelling: LEGACY', $findings[0]->message);
        $this->assertStringContainsString('legacy `board_id` spelling', $findings[0]->message);
        $this->assertStringContainsString('card#7325', $findings[0]->message);
    }

    /**
     * The scope header is TWO values, and either alone is an isolation violation — a test
     * that only mismatched the board would pass with the swimlane clause deleted, which is
     * the half of the filter that carries per-agent lane isolation.
     */
    public function test_a_swimlane_only_mismatch_fails(): void
    {
        $this->fakeResult(['configured_board_id' => 10, 'swimlane_id' => 99]);

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('board=10 swimlane=99', $findings[0]->message);
    }

    /**
     * A missing scope header is not a match — it renders as `null`, and it still fails.
     *
     * ⛔ AND THE TAIL'S CAUSE IS THE ONE THIS BRANCH HAS (card#7325). "Answered no header
     * under either spelling" and "answered another agent's header" are different causes
     * with different remediations, and the tail this replaced offered them as one
     * parenthetical guess. The spelling is READ, so the cause is stated from it: nothing
     * here shows which agent the bearer reached, and the operator is sent at the endpoint
     * — a wrong vhost, a relay, or any JSON service answering `{"ok":true,"result":{}}`
     * produces exactly this response — never at a token path this state says nothing
     * about, which the spelling sentence beside it would deny in the same string.
     */
    public function test_an_absent_scope_header_fails_as_a_mismatch(): void
    {
        $this->fakeResult(['cards_by_stage' => []]);

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);
        $this->assertStringContainsString('Header spelling: NEITHER', $findings[0]->message);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('board=null swimlane=null', $findings[0]->message);
        $this->assertStringContainsString('does not show which agent the presented bearer reached', (string) $findings[0]->detail);
        $this->assertSame('check what '.self::ENDPOINT.' actually reached, and correct it to this bridge\'s /agent-tools/call', $findings[0]->remedy);
        $this->assertStringNotContainsString('DIFFERENT agent', $findings[0]->message);
        $this->assertStringNotContainsString($this->dir.'/prod-agent', $findings[0]->message);
    }

    public function test_a_200_without_a_result_object_fails(): void
    {
        Http::fake(fn () => Http::response(['error' => 'no such tool']));

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('200 but the response carries no `result` object — cannot confirm board_my_cards ran', $findings[0]->summary);
        $this->assertSame('error: no such tool', $findings[0]->detail);
        $this->assertNull($findings[0]->remedy);
    }

    /**
     * Each 403 below is the page the bridge's own gate renders, so the probe is held to what
     * an operator's endpoint actually returns rather than to a hand-written body.
     */
    public function test_a_403_from_a_proxy_names_the_header_the_gate_refused(): void
    {
        $page = $this->gateRefusalPage(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '203.0.113.9']);
        Http::fake(fn () => Http::response($page, 403));

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('403 (loopback gate refused): the request arrived carrying the forwarding header x-real-ip, so a reverse proxy or tunnel stands in front of the endpoint', $findings[0]->summary);
        // The hosts recipe cannot help where the proxy is on this box, and a proxy that drops the header opens the gate.
        $this->assertSame('point the endpoint past the proxy, here and in the seat\'s BRIDGE_TOOLS_ENDPOINT, at a vhost of this bridge that listens on loopback only: `http://127.0.0.1:<port>/agent-tools/call` (docs/board-tools.md § Same-box enablement, step 1, the loopback-port vhost)', $findings[0]->remedy);
        $this->assertStringContainsString('Do not make the proxy drop it', (string) $findings[0]->detail);
        $this->assertStringNotContainsString('TCP peer is not loopback', $findings[0]->message);
    }

    public function test_a_403_naming_no_forwarding_header_is_the_public_peer_trap(): void
    {
        $page = $this->gateRefusalPage(['REMOTE_ADDR' => '203.0.113.9']);
        Http::fake(fn () => Http::response($page, 403));

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString("403 (loopback gate refused): the request's TCP peer is not loopback", $findings[0]->message);
        $this->assertSame(self::HOSTS_RECIPE, $findings[0]->remedy);
        $this->assertStringNotContainsString('forwarding header', $findings[0]->message);
    }

    /**
     * A 403 the gate did not write (an Apache `Require` denial, a tunnel's or WAF's own page)
     * is not reported as either of the gate's causes.
     */
    public function test_a_403_the_gate_did_not_write_is_not_blamed_on_the_gate(): void
    {
        Http::fake(fn () => Http::response(['error' => 'nope'], 403));

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString("403 from something other than the bridge's loopback gate", $findings[0]->message);
        $this->assertSame(self::HOSTS_RECIPE, $findings[0]->remedy);
        $this->assertStringNotContainsString('loopback gate refused', $findings[0]->message);
        $this->assertStringNotContainsString('TCP peer is not loopback', $findings[0]->message);
    }

    /** @param  array<string, string>  $server */
    private function gateRefusalPage(array $server): string
    {
        $response = $this->call('POST', '/agent-tools/call', [], [], [], $server + ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{}');
        $response->assertStatus(403);

        return (string) $response->getContent();
    }

    public function test_a_401_names_the_bearer(): void
    {
        Http::fake(fn () => Http::response(['error' => 'nope'], 401));

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('401 (bearer rejected)', $findings[0]->message);
        $this->assertSame("make sure that this install answers the endpoint and not another one on the machine, and that the user the receiver runs as can read {$this->dir}/prod-agent; if a `the same auth token is shared` FAIL line names this agent, follow its fix", $findings[0]->remedy);
    }

    public function test_another_non_2xx_reports_the_body(): void
    {
        Http::fake(fn () => Http::response('gateway exploded', 502));

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('→ HTTP 502 — the tool call did not succeed', $findings[0]->summary);
        $this->assertSame('body: gateway exploded', $findings[0]->detail);
    }

    public function test_a_connection_failure_fails(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 7: connection refused'));

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('could NOT connect to '.self::ENDPOINT.' (cURL error 7: connection refused)', $findings[0]->message);
        $this->assertStringStartsWith('correct the endpoint so that the bridge\'s vhost answers /agent-tools/call on it', (string) $findings[0]->remedy);
        $this->assertStringContainsString('never turn verification off', (string) $findings[0]->remedy);
    }

    /**
     * Renamed from `test_an_unreadable_bearer_…` (card#5778): the fixture is a 0644 file,
     * which is the INSECURE-PERMS fault, and the two stopped being one thing when
     * present-but-unreadable got its own arm below. `chmod 600` is the right remedy HERE
     * and only here.
     */
    public function test_an_insecure_perms_bearer_fails_without_probing(): void
    {
        Http::fake();
        $path = $this->token('loose', 'shhh', 0o644);

        $findings = $this->findingsFor([$this->httpAgent('prod-agent', $path)]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('bearer not readable — ', $findings[0]->message);
        $this->assertSame("chmod 600 {$path}, then re-run bridge:check", $findings[0]->remedy);
        Http::assertNothingSent();
    }

    /**
     * The card#5778 arm: the bearer is PRESENT with a correct mode and this process still
     * cannot read it (owned by another OS user). It used to leave `SecretFile::read` as an
     * uncaught `ErrorException` and abort the whole run.
     *
     * STAYS `fail` — this probe certifies its OWN run, which the operator explicitly asked
     * for, and it presented no bearer in either world. What it must NOT do is inherit the
     * perms arm's remedy: the mode is already correct, so `chmod 600` would send the
     * operator to loosen permissions on a healthy bearer.
     */
    public function test_a_present_but_unreadable_bearer_fails_without_probing_and_does_not_advise_chmod(): void
    {
        Http::fake();
        $path = $this->token('unreadable', 'shhh', 0o000);
        clearstatcache(true, $path);
        if (is_readable($path)) {
            $this->markTestSkipped('this process reads through mode 0000 (running as root?) — the unreadable state is not reachable here');
        }

        $findings = $this->findingsFor([$this->httpAgent('prod-agent', $path)]);

        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('exists but the user running bridge:check cannot read it', $findings[0]->summary);
        $this->assertStringContainsString('re-run bridge:check as a user that can read it', $findings[0]->message);
        $this->assertStringNotContainsString('chmod 600', $findings[0]->message);
        Http::assertNothingSent();
    }

    public function test_an_absent_bearer_fails_without_probing(): void
    {
        Http::fake();

        $findings = $this->findingsFor([$this->httpAgent('prod-agent', $this->dir.'/absent')]);

        // STAYS `fail` (DL-259, card#5698): the operator asked for certification with
        // --probe-tools and this probe presented no bearer, which is certain in both
        // worlds. Only the CLAIM changed — `is_file()` is false for EACCES exactly as for
        // ENOENT, so it may no longer name absence as the sole cause and send the operator
        // to re-mint a token that is already there.
        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString("no usable bearer at {$this->dir}/absent", $findings[0]->message);
        $this->assertStringContainsString('denies this process traversal', $findings[0]->message);
        $this->assertStringStartsWith('re-run bridge:check as a user that can read it (the user the receiver runs as); if the file is missing or empty, remove the file if it is empty', (string) $findings[0]->remedy);
        // The old single-cause claim, pinned as an ABSENCE: asserting only the new
        // sentence would stay green if the fix appended it alongside the wrong one.
        $this->assertStringNotContainsString("no bearer at {$this->dir}/absent — run bridge:provision-tools", $findings[0]->message);
        Http::assertNothingSent();
    }

    /**
     * The continue, not the return: the ssh agent is NAMED and the HTTP agent after it is
     * still certified. Ordered deliberately — ssh first.
     */
    public function test_an_ssh_agent_is_named_and_the_probe_continues(): void
    {
        $this->fakeResult(['board_id' => 10, 'swimlane_id' => 4, 'cards_by_stage' => []]);

        $findings = $this->findingsFor([$this->sshAgent('ssh-agent'), $this->httpAgent('http-agent')]);

        $this->assertCount(2, $findings);
        $this->assertSame(Severity::Warn, $findings[0]->severity);
        $this->assertSame('board_tools probe: agent ssh-agent: uses the ssh transport — --probe-tools (HTTP) cannot certify it', $findings[0]->summary);
        $this->assertSame('run `php artisan bridge:check --probe-tools-ssh=<user@host>` as a user that holds the agent\'s pinned key, or have the seat make one board-tools call', $findings[0]->remedy);
        $this->assertSame(Severity::Ok, $findings[1]->severity);
        $this->assertStringContainsString('agent http-agent', $findings[1]->message);
    }

    public function test_the_bearer_is_presented_to_the_endpoint(): void
    {
        $this->fakeResult(['board_id' => 10, 'swimlane_id' => 4, 'cards_by_stage' => []]);

        $this->findingsFor([$this->httpAgent('prod-agent')]);

        Http::assertSent(function ($request) {
            return $request->url() === self::ENDPOINT
                && $request['tool'] === 'board_my_cards'
                && $request->hasHeader('Authorization', 'Bearer probe-secret');
        });
    }

    private function token(string $name, string $value = 'probe-secret', int $mode = 0o600): string
    {
        $path = $this->dir.'/'.$name;
        File::put($path, $value);
        chmod($path, $mode);

        return $path;
    }

    // ─── foreign text, ESCAPED AT THE INTERPOLATION (card#9121, card#9200, DL-366) ───

    /** An ANSI erase-display, a forged finding-shaped line, and an unterminated RTL override. */
    private const FOREIGN_PAYLOAD = "\x1b[2J\nagent prod-agent: channel socket live\u{202E}";

    /**
     * ⛔ THE ERROR DETAIL THIS PROBE ECHOES IS THE RESPONDER'S, NOT THIS INSTALL'S
     * (card#9121, DL-366). `$endpoint` is an operator-supplied URL this check does not
     * otherwise constrain, and behind it the tool door relays a kanban response — so neither
     * the envelope's `error` string nor the raw body snippet is text this install authored,
     * and both were reaching the terminal verbatim.
     *
     * ⚑ `probeErrorDetail()` escapes the RESPONDER's bytes INSIDE its label rather than
     * wrapping the whole phrase, and the reason is the cap: folding `body: ` into the escaped
     * span would spend six of that span's own 200 characters, reporting a legitimate 200-byte
     * body as truncated. (It used to return the two halves separately so a renderer could
     * match the foreign one; there is nothing left to match — card#9200.)
     *
     * @param  array<string, mixed>|string  $body
     */
    #[DataProvider('responderChosenDetail')]
    public function test_a_detail_the_responder_chose_is_declared_as_untrusted(int $status, array|string $body): void
    {
        Http::fake(fn () => Http::response($body, $status));

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $echoing = array_values(array_filter(
            $findings,
            static fn (Finding $f): bool => str_contains($f->message, '\x1B[2J'),
        ));
        $this->assertNotEmpty($echoing, 'the fixture must reach an arm that echoes the responder detail');
        foreach ($echoing as $finding) {
            $rendered = $finding->message;
            // PRESENCE WITNESS, not merely an absence: an absence-only assertion is also
            // satisfied by a change that DROPPED the detail, which would withhold the one
            // part of the line naming the actual fault.
            $this->assertStringContainsString('\x1B[2J', $rendered, "undeclared span in: {$finding->message}");
            $this->assertStringContainsString('\x{202E}', $rendered);
            $this->assertStringContainsString('agent prod-agent: channel socket live', $rendered);
            $this->assertStringNotContainsString("\x1b", $rendered);
            // The parts are the only line breaks: the responder's own newline adds none.
            $this->assertStringNotContainsString("\n", (string) $finding->detail);
            $this->assertStringNotContainsString("\n", $finding->summary);
        }
    }

    /** @return array<string, array{0: int, 1: array<string, mixed>|string}> */
    public static function responderChosenDetail(): array
    {
        return [
            'a non-2xx carrying an envelope error' => [502, ['error' => self::FOREIGN_PAYLOAD]],
            'a non-2xx carrying a raw body' => [500, self::FOREIGN_PAYLOAD],
            'a 200 with no result object, error arm' => [200, ['error' => self::FOREIGN_PAYLOAD]],
            'a 200 with no result object, body arm' => [200, self::FOREIGN_PAYLOAD],
        ];
    }

    /**
     * DECLARED PRECAUTIONARILY, and the test says so rather than claiming a demonstrated
     * attacker channel: the message is composed by the HTTP client, but `$endpoint` is an
     * arbitrary operator-supplied URL and what a transport failure against it puts in the
     * string is not established locally. The CONTRAST is the point — the two
     * unreadable-bearer arms above stay UNDECLARED, because their subject is this operator's
     * own token file, which this install vouches for.
     */
    public function test_a_connection_failure_message_is_declared_as_untrusted(): void
    {
        Http::fake(fn () => throw new ConnectionException(self::FOREIGN_PAYLOAD));

        $findings = $this->findingsFor([$this->httpAgent('prod-agent')]);

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertForeignValueEscapedInto($findings[0]->message, self::FOREIGN_PAYLOAD);
        $this->assertStringContainsString('\x1B[2J', $findings[0]->message);
        $this->assertStringNotContainsString("\x1b", $findings[0]->message);
    }

    /**
     * card#11283 / DL-461 SF-1: a scope-less agent is probed with the write-nothing
     * `ci_await_cancel`, never `board_my_cards` (which it would be refused), and the ok line says
     * there is no board window to match.
     */
    public function test_a_scope_less_agent_is_probed_with_a_write_nothing_ci_call(): void
    {
        $this->fakeResult(['repo' => 'bridge-probe/no-such-repo', 'head_sha' => str_repeat('0', 40), 'cancelled' => false]);
        $agent = AgentConfig::fromArray('impl', [
            'subscriptions' => [],
            'board_tools' => ['enabled' => true, 'transport' => 'http', 'auth' => ['token_path' => $this->token('impl')]],
        ]);

        $findings = $this->findingsFor([$agent]);

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Ok, $findings[0]->severity);
        $this->assertStringContainsString('scope-less (CI tools only)', $findings[0]->message);
        Http::assertSent(fn ($r): bool => $r['tool'] === 'ci_await_cancel'
            && $r['args'] === ['repo' => 'bridge-probe/no-such-repo', 'head_sha' => str_repeat('0', 40)]
            && $r['caller'] === 'probe');
        Http::assertNotSent(fn ($r): bool => $r['tool'] === 'board_my_cards');
    }

    private function httpAgent(string $name, ?string $tokenPath = null): AgentConfig
    {
        return AgentConfig::fromArray($name, [
            'identity' => ['kanban_user_id' => 1],
            'subscriptions' => [],
            'board_tools' => [
                'enabled' => true,
                'transport' => 'http',
                'auth' => ['token_path' => $tokenPath ?? $this->token($name)],
                'board_id' => 10,
                'swimlane_id' => 4,
                'create_stage_id' => 55,
            ],
        ]);
    }

    private function sshAgent(string $name): AgentConfig
    {
        return AgentConfig::fromArray($name, [
            'identity' => ['kanban_user_id' => 1],
            'subscriptions' => [],
            'board_tools' => ['enabled' => true, 'transport' => 'ssh', 'board_id' => 11, 'swimlane_id' => 5, 'create_stage_id' => 55],
        ]);
    }

    /** @param array<string, mixed> $result */
    private function fakeResult(array $result): void
    {
        Http::fake(fn () => Http::response(['result' => $result]));
    }

    /**
     * @param  list<AgentConfig>  $enabled
     * @return list<Finding>
     */
    private function findingsFor(array $enabled): array
    {
        $ctx = new CheckContext;
        $ctx->boardToolsEnabled = $enabled;

        return $this->findingsOf((new BoardToolsHttpProbeCheck(self::ENDPOINT)), $ctx);
    }
}
