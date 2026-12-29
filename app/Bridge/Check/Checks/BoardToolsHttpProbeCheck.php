<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\CheckDisposition;
use App\Bridge\Check\OptInCheck;
use App\Bridge\ClientUpdate\ExemptCaller;
use App\Bridge\Exceptions\InsecureSecretPermsException;
use App\Bridge\Exceptions\UnreadableSecretException;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\BoardToolsConfig;
use App\Bridge\Support\Finding;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\UntrustedText;
use App\Bridge\Tools\BoardToolAgentResolver;
use App\Bridge\Tools\BoardToolsScopeHeader;
use App\Bridge\Tools\ScopeHeaderSpelling;
use App\Http\Middleware\LoopbackOnly;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The opt-in live board-tools HTTP probe (DL-217, `--probe-tools=<endpoint>`), migrated out
 * of `CheckCommand::probeBoardToolsEndpoint()` (DL-242 stage 7b).
 *
 * For each agent with an enabled `board_tools` block and a readable bearer, POST a
 * `board_my_cards` over the REAL network path (TLS verify on) to the endpoint the channel
 * server will use, and certify the round trip:
 *  - the loopback gate admits the call. A 403 is told apart by the gate's own text in the
 *    page: a proxy in front of the endpoint added a forwarding header (named, DL-503, DL-504);
 *    the on-box public-IP peer trap; or, with neither text present, a 403 something other
 *    than the gate wrote;
 *  - the bearer authenticates (a 401 names the token path / collision);
 *  - the answering agent is the one this bearer was minted for: the result HEADER
 *    (`result.configured_board_id` / `result.swimlane_id`, read through
 *    {@see BoardToolsScopeHeader}) must equal the configured scope. ⛔ That header is an
 *    identity ECHO of the resolved agent's own config, so a mismatch is a real finding — the
 *    bearer reached a DIFFERENT agent's window — while a match certifies resolution and NOT
 *    that the fail-closed row filter ran, which config compared against config cannot show.
 *    Since card#11267 `board_my_cards`' cards carry their own `swimlane_id`, but that list holds
 *    the seat's ASSIGNED cards from any lane beside its lane's unassigned ones, so a card outside
 *    the configured lane is not evidence the lane filter failed — the filter still has no
 *    observable here; since DL-302 the BOARD axis does have
 *    one (`result.board_id` / `result.board_observed`, read off the rows), and this probe
 *    does not yet assert on it — adding a fail arm there changes what bridge:check rejects.
 *
 * IT FAILS WHERE THE OFFLINE LEGS ONLY REPORT. A connection failure, non-2xx or identity
 * mismatch yields `fail` (→ non-zero exit): this probe CERTIFIES the enablement before an
 * operator flips traffic on, so "could not certify" is the answer it exists to refuse.
 *
 * REGISTERED UNCONDITIONALLY, RUN UNCONDITIONALLY, SILENT WHEN NOT REQUESTED (plan
 * constraint (a)) — the endpoint is a CONSTRUCTOR ARGUMENT and a null one yields nothing,
 * exactly as its ssh sibling holds `--probe-tools-ssh`. Stage 8 made that silence
 * DECLARED via {@see OptInCheck::wasRequested()}, so the inventory records
 * {@see CheckDisposition::NotRequested} — no statement about the
 * install — rather than collapsing it onto "ran and found nothing".
 *
 * THE FLAG-GIVEN-BUT-NOTHING-TO-PROBE STATE IS NOT THAT CASE and still yields a `warn`:
 * the operator asked, so an answer is owed. Only the flag's ABSENCE is a disposition.
 *
 * AN SSH-TRANSPORT AGENT IS NAMED, NEVER SKIPPED (F6, card 4952). `--probe-tools` is the
 * HTTP door; an ssh agent has no bearer or endpoint to exercise here, and passing over it
 * silently would certify NOTHING while looking like a clean run (canon #9). It gets a warn
 * naming the probe that CAN certify it.
 */
final class BoardToolsHttpProbeCheck implements OptInCheck
{
    private const HOSTS_RECIPE = 'use the /etc/hosts recipe: pin the bridge\'s own host name to loopback (`127.0.0.1 <bridge-hostname>`) and use https://<bridge-hostname>/agent-tools/call here and in BRIDGE_TOOLS_ENDPOINT; or use the loopback-port vhost, which changes no name lookup (docs/board-tools.md § Same-box enablement, step 1)';

    /** @param string|null $endpoint the `--probe-tools` value; null when the flag was not passed */
    public function __construct(private readonly ?string $endpoint) {}

    public function id(): string
    {
        return 'board_tools.http_live_probe';
    }

    public function wasRequested(): bool
    {
        return $this->endpoint !== null;
    }

    /**
     * @return iterable<Finding>
     */
    public function run(CheckContext $ctx): iterable
    {
        $endpoint = $this->endpoint;
        if ($endpoint === null) {
            return;   // CheckDisposition::NotRequested — declared via wasRequested() (DL-242 stage 8)
        }
        if ($ctx->boardToolsEnabled === []) {
            yield Finding::warn('board_tools probe: --probe-tools was given but no agent has an enabled board_tools block — nothing to probe.');

            return;   // nothing to certify is not a failure
        }

        foreach ($ctx->boardToolsEnabled as $cfg) {
            yield from $this->probeAgent($endpoint, $cfg);
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function probeAgent(string $endpoint, AgentConfig $cfg): iterable
    {
        $bt = $cfg->boardTools;
        $name = $cfg->agentName;
        if ($bt !== null && $bt->transport === 'ssh') {
            yield Finding::warn("board_tools probe: agent {$name}: uses the ssh transport — --probe-tools (HTTP) cannot certify it")
                ->withRemedy('run `php artisan bridge:check --probe-tools-ssh=<user@host>` as a user that holds the agent\'s pinned key, or have the seat make one board-tools call');

            return;
        }
        if ($bt === null || $bt->tokenPath === null) {
            // Defensive: an enabled HTTP agent ⇒ tokenPath non-null by construction
            // (ssh agents handled above). DELIBERATELY LEFT UNDECLARED (card#5596) —
            // it is the only way past this method without yielding, and it is
            // unreachable, so if every enabled agent took it the run SHOULD disclose
            // an undeclared silence rather than have a declaration vouch for a state
            // that cannot happen.
            return;
        }
        $token = $this->bearerOf($name, $bt, $bt->tokenPath);
        if ($token instanceof Finding) {
            yield $token;

            return;
        }

        try {
            $resp = Http::withToken($token)->acceptJson()->timeout(10)
                ->post($endpoint, $bt->isScopeless() ? ExemptCaller::scopelessProbeBody() : ExemptCaller::probeBody());
        } catch (ConnectionException $e) {
            // ESCAPED PRECAUTIONARILY (card#9200, DL-366), and the reason is stated
            // rather than claimed: this message is composed by the HTTP client, but
            // `$endpoint` is an arbitrary operator-supplied URL and what a transport
            // failure against it puts in the string is NOT established locally. The two
            // bearer-read arms above are the contrast and stay UNESCAPED — their
            // subject is this operator's own token file, which this install vouches for.
            yield Finding::fail("board_tools probe: agent {$name}: could NOT connect to {$endpoint} (".UntrustedText::forOperator(RedactedErrorText::of($e)).')')
                ->withRemedy("correct the endpoint so that the bridge's vhost answers /agent-tools/call on it (docs/board-tools.md § Same-box enablement, step 1), and give the channel server the same value in BRIDGE_TOOLS_ENDPOINT. For a certificate error, use the host name the certificate is for; never turn verification off")
                ->withDetail('the bridge vhost/endpoint is wrong or not answering');

            return;
        }

        yield $this->refusal($endpoint, $name, PastedSecretShape::displayPathSetting($bt->tokenPath), $resp)
            ?? $this->answer($endpoint, $name, $bt, $resp);
    }

    /** The agent's bearer, or the finding that says why this probe has none to present. */
    private function bearerOf(string $name, BoardToolsConfig $bt, string $path): string|Finding
    {
        $shownBearer = PastedSecretShape::displayPathSetting($path);
        // An enabled agent whose bearer can't be presented IS a broken enablement —
        // the probe certifies before the operator flips traffic on, so these fail
        // (unlike the offline checks, which never do).
        try {
            $token = SecretFile::read($path);
        } catch (UnreadableSecretException) {
            // STAYS `fail` on the same ground as the no-usable-bearer arm below — this
            // probe asserts about its OWN certification, which the operator explicitly
            // asked for — but it must not inherit the sibling arm's `chmod 600`: the
            // mode is very likely already correct and the fault is ownership, so that
            // remedy would send the operator to loosen perms on a healthy bearer.
            return Finding::fail("board_tools probe: agent {$name}: bearer not readable — ".SecretFile::unreadableFault($path).', so this probe cannot certify this agent')
                ->withRemedy('re-run bridge:check as a user that can read it (the user the receiver runs as)');
        } catch (InsecureSecretPermsException) {
            return Finding::fail("board_tools probe: agent {$name}: bearer not readable — ".SecretFile::permsFault($path).', so this probe cannot certify this agent')
                ->withRemedy(SecretFile::permsRemedy($path).', then re-run bridge:check');
        }
        if ($token === null) {
            // STAYS `fail`, and does NOT adopt PathVisibility the way the resolver's
            // twin read of this same file did (DL-254) — the InstallConfigDirCheck
            // precedent, not the BoardToolAgentResolver one (DL-259, card#5698).
            // The resolver asserts about the RUNTIME's enablement while running as
            // the wrong OS user, so an unseeable token makes its claim false. This
            // leg asserts about its OWN certification, which the operator explicitly
            // asked for with --probe-tools: in BOTH worlds — absent, or present and
            // unseeable — THIS PROBE certified nothing for this agent, a fact about
            // the run known with certainty. Only the CLAIM was wrong: `is_file()`
            // (via SecretFile::read) is false for EACCES exactly as for ENOENT, so
            // naming just one sent the operator to re-mint a token that may already
            // be there and readable by the web user the runtime actually serves as.
            return Finding::fail("board_tools probe: agent {$name}: no usable bearer at {$shownBearer}, so this probe cannot certify this agent")
                ->withRemedy('re-run bridge:check as a user that can read it (the user the receiver runs as); if the file is missing or empty, '.BoardToolAgentResolver::missingBearerRemedy($name, $bt))
                ->withDetail('it is absent or empty, or a directory above it denies this process traversal (the read cannot distinguish them; the bridge commonly runs as a different OS user than the agent)');
        }

        return $token;
    }

    /** The finding for a non-2xx answer, or null for a 2xx. */
    private function refusal(string $endpoint, string $name, string $shownBearer, Response $resp): ?Finding
    {
        $status = $resp->status();
        if ($status === 403) {
            $at = "board_tools probe: agent {$name}: {$endpoint} → 403";
            $header = $this->refusedForwardingHeader($resp);

            return match (true) {
                $header !== null => Finding::fail("{$at} (loopback gate refused): the request arrived carrying the forwarding header {$header}, so a reverse proxy or tunnel stands in front of the endpoint")
                    ->withRemedy('point the endpoint past the proxy, here and in the seat\'s BRIDGE_TOOLS_ENDPOINT, at a vhost of this bridge that listens on loopback only: `http://127.0.0.1:<port>/agent-tools/call` (docs/board-tools.md § Same-box enablement, step 1, the loopback-port vhost)')
                    ->withDetail('this probe does not send that header, so the proxy added it. Do not make the proxy drop it: the gate would then let every caller of that proxy in'),
                str_contains($resp->body(), LoopbackOnly::PEER_REFUSAL) => Finding::fail("{$at} (loopback gate refused): the request's TCP peer is not loopback")
                    ->withRemedy(self::HOSTS_RECIPE)
                    ->withDetail('an https://<public-host>/… endpoint makes the kernel pick the box\'s PUBLIC IP as the source'),
                default => Finding::fail("{$at} from something other than the bridge's loopback gate, so the call never reached the board tools")
                    ->withRemedy(self::HOSTS_RECIPE)
                    ->withDetail("the gate's refusal text is not in the response: a web-server access rule, or a proxy, tunnel or firewall in front of the endpoint refused the call ({$this->probeErrorDetail($resp)})"),
            };
        }
        if ($status === 401) {
            return Finding::fail("board_tools probe: agent {$name}: {$endpoint} → 401 (bearer rejected): the presented token resolves to no agent there")
                ->withRemedy("make sure that this install answers the endpoint and not another one on the machine, and that the user the receiver runs as can read {$shownBearer}; if a `the same auth token is shared` FAIL line names this agent, follow its fix")
                ->withDetail('the seat\'s channel server must present the same file (BRIDGE_TOOLS_TOKEN_FILE), or it gets this answer too');
        }
        if (! $resp->successful()) {
            return Finding::fail("board_tools probe: agent {$name}: {$endpoint} → HTTP {$status} — the tool call did not succeed")
                ->withDetail($this->probeErrorDetail($resp));
        }

        return null;
    }

    /** What a 2xx answer certifies. */
    private function answer(string $endpoint, string $name, BoardToolsConfig $bt, Response $resp): Finding
    {
        $shownBearer = PastedSecretShape::displayPathSetting((string) $bt->tokenPath);
        $result = $resp->json('result');
        $probed = $bt->isScopeless() ? 'ci_await_cancel' : 'board_my_cards';
        if (! is_array($result)) {
            return Finding::fail("board_tools probe: agent {$name}: 200 but the response carries no `result` object — cannot confirm {$probed} ran")
                ->withDetail($this->probeErrorDetail($resp));
        }
        if ($bt->isScopeless()) {
            // card#11283: a scope-less agent has no board window to echo; the bearer is
            // per-agent, so a 200 from the dispatcher's CI-tool path IS this agent's door.
            return Finding::ok("board_tools probe: agent {$name}: {$endpoint} → 200; scope-less (CI tools only) — ci_await_cancel answered through this agent's bearer and wrote nothing (no await existed on the probe head). There is no board window to match.");
        }
        $header = BoardToolsScopeHeader::read($result);
        $gotBoard = $header->boardId;
        $gotSwimlane = $header->swimlaneId;
        if ($gotBoard !== $bt->boardId || $gotSwimlane !== $bt->swimlaneId) {
            return Finding::fail("board_tools probe: agent {$name}: IDENTITY MISMATCH — board_my_cards answered for board=".($gotBoard ?? 'null').' swimlane='.($gotSwimlane ?? 'null').", but this agent is configured for board {$bt->boardId} / swimlane {$bt->swimlaneId}")
                ->withRemedy($header->boardSpelling->mismatchRemedy(
                    credentialFix: "make sure that this install answers the endpoint and not another one on the machine; if it does, look for a token collision or a mis-pinned bearer at {$shownBearer} (each agent needs a token of its own)",
                    routeFix: "check what {$endpoint} actually reached, and correct it to this bridge's /agent-tools/call",
                ))
                ->withDetail($header->boardSpelling->mismatchCause('the presented bearer')
                    .($header->boardSpelling === ScopeHeaderSpelling::Absent ? ' A wrong vhost, a relay, or any JSON service answering `{"ok":true,"result":{}}` answers a probe exactly this way.' : '')
                    .' It says nothing about the bridge-side lane filter, which this response has no observable for. '.$header->boardSpelling->note());
        }
        $stageGroups = is_array($result['cards_by_stage'] ?? null) ? count($result['cards_by_stage']) : 0;

        return Finding::ok("board_tools probe: agent {$name}: {$endpoint} → 200; window scoped to board {$bt->boardId} / swimlane {$bt->swimlaneId} ({$stageGroups} stage group(s)). The scope header is an identity echo — matching it certifies that this bearer resolved to THIS agent, not that the bridge-side lane filter ran (config matching config is true whatever the rows held); the measured half is the response's own board_id/board_observed. ".$header->boardSpelling->note());
    }

    /**
     * The header the gate names in its 403 page, or null when the page names none. The name is
     * matched as `[a-z0-9-]` only, so nothing the responder wrote beyond a header-name charset
     * reaches the finding.
     */
    private function refusedForwardingHeader(Response $resp): ?string
    {
        return preg_match('/'.preg_quote(LoopbackOnly::FORWARDING_REFUSAL, '/').' ([a-z0-9-]+)/', $resp->body(), $m) === 1
            ? $m[1]
            : null;
    }

    /**
     * The error detail this probe echoes, with the RESPONDER's own bytes escaped and the
     * label this install wrote left alone (card#9200, DL-366).
     *
     * ⛔ BOTH ARMS ARE FOREIGN. `$endpoint` is an operator-supplied URL that this check does
     * not otherwise constrain, and behind it the tool door relays a kanban response — so
     * neither the envelope's `error` string nor the raw body is text this install authored.
     * The escape is applied INSIDE the label rather than around the whole phrase so the
     * label does not consume the span's own character cap.
     */
    private function probeErrorDetail(Response $resp): string
    {
        $error = $resp->json('error');

        return is_string($error) && $error !== ''
            ? 'error: '.UntrustedText::forOperator($error)
            : 'body: '.UntrustedText::forOperator(substr($resp->body(), 0, 200));
    }
}
