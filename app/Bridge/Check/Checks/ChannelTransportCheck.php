<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\PerAgentCheck;
use App\Bridge\Check\Silence;
use App\Bridge\ClientUpdate\SeatClientLedger;
use App\Bridge\Exceptions\PathResolvesToNoFileException;
use App\Bridge\Exceptions\UnreadableFileException;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\ChannelProbeEnvironment;
use App\Bridge\Support\Finding;
use App\Bridge\Support\HumanAge;
use App\Bridge\Support\PathVisibility;
use App\Bridge\Support\UntrustedPathContents;
use App\Bridge\Support\UntrustedText;
use Throwable;

/**
 * Whether this agent's live-wake channel can actually be reached — the socket legs
 * (DL-039, FR #2444) and their HTTP counterparts — migrated out of
 * `CheckCommand::handle()`'s per-agent loop (DL-242 stage 5b).
 *
 * ONE CHECK FOR BOTH TRANSPORTS, because an agent has one: the inline code selected them
 * with an `elseif`, and two checks would each have to re-derive that exclusivity (the
 * HTTP one asserting `socket === null` to stay off a socket install). Owning the
 * selection here keeps the derivation in one place.
 *
 * EACH LEG ANSWERS A DIFFERENT QUESTION, WHICH IS WHY THERE ARE FOUR.
 * - The PARENT DIR is config-vs-host: the socket itself may legitimately be absent at
 *   preflight (the channel server has not started), but a missing or unwritable parent
 *   is a real misconfig — classically a uid mismatch after a host restore, because the
 *   path pins `/run/user/<uid>`. It makes live-wake silently no-op.
 * - The `.FAILED` MARKER is the connector's own report: a session that lost the bind
 *   race exits with a message Claude Code swallows, leaving that session deaf
 *   invisibly. Surfacing the marker is what makes it loud on demand.
 * - The LIVENESS PROBE is the one leg that distinguishes a live listener from a stale
 *   socket. A present socket file proves nothing — the bridge would still push HTTP 202
 *   at a dead endpoint and record the dispatch as done. ⚠ Since card#9172/DL-370 it no
 *   longer CALLS that `delivered`: a dispatch that ran one logs
 *   `bridge dispatch: channel_push unconfirmed`, and a push that reached the transport
 *   adds its own `bridge channel_push: accepted by transport (unconfirmed)` line — which
 *   is what a 202 on this transport establishes and no more. That narrows what an
 *   operator can misread out of the ledger; it is not a substitute for this leg, which is
 *   the only one that goes and looks.
 * - The ABSENT-SOCKET leg asks whether a session is live ELSEWHERE when the configured
 *   socket does not exist — see `self::absentSocketLeg()`. Without it, "no session" and
 *   "a session bound under another channel name" printed the same nothing.
 *
 * NEVER FAIL, THROUGHOUT: at preflight the channel server legitimately may not be
 * up yet, and the socket is its to create. Said "WARN, NEVER FAIL" until DL-251 — the
 * HTTP arm's no-explicit-port exit is `unvalidated`, because with no port there is
 * nothing to connect to and the liveness leg never ran.
 *
 * TOPOLOGY CAVEAT ON THE HTTP ARM. `bridge:check` runs on the RECEIVER host, so for a
 * remote/tunneled agent the connector AND its `…http-<port>.FAILED` marker live on the
 * AGENT host, unreachable from here — the launcher surfaces that marker there (FR-1).
 * The marker read here is therefore best-effort for the co-located case, keyed on the
 * agent name as the best available proxy for the server's own `BRIDGE_CHANNEL_NAME`; a
 * miss is harmless. What IS meaningful cross-host is the probe: a TCP connect to the
 * loopback endpoint reaches the remote listener through the tunnel's local end.
 * ⛔ AND THE HTTP MARKER LEG DOES NOT RUN AT ALL WITHOUT `XDG_RUNTIME_DIR` (card#9121,
 * DL-366): with no per-user runtime dir there is no path a marker could sit at that this
 * process could attribute to the connector, so the leg reports `unvalidated` and reads
 * nothing rather than reading a world-writable one. The SOCKET marker is unaffected — its
 * directory belongs to the agent account, which is a trust relationship the install
 * already has.
 *
 * THE PROBE IS THE ONLY HOST FACT BEHIND A SEAM — see {@see ChannelProbeEnvironment} for
 * why the filesystem legs are not. NO GOLDEN FIXTURE REACHES EITHER PROBE OR THE HTTP
 * MARKER: the unix probe needs a socket file no fixture creates, the one `channel.url`
 * fixture has no port, and no fixture writes a marker. THE COMMAND-LEVEL SUITE DOES REACH
 * BOTH PROBES, though — mutating them reds
 * `BridgeCommandsTest::test_check_reports_channel_socket_live_when_a_process_accepts_the_connection`
 * (which stands up a real in-process listener, on every host — card#7209 removed the fork
 * and with it the `pcntl` skip) and
 * `::test_check_reports_channel_http_endpoint_live_when_listener_present`. The MARKER leg
 * was not in that mutation run, so nothing here claims a whole-suite scope for it.
 * `ChannelTransportCheckTest` is what asserts all three directly. (Named, never
 * `{@see}`-linked: pint would turn the FQCN into a real `use`.)
 */
final class ChannelTransportCheck implements PerAgentCheck
{
    /**
     * ONE tail for BOTH transports' bind-FAILURE marker findings, and it adds NOTHING the
     * marker did not say.
     *
     * ⭐ WHY IT NAMES NO CAUSE. The tails this replaced asserted one — "so another session
     * holds the channel … Close the duplicate session" (unix) and "a TCP-port bind race"
     * (http). The bridge cannot establish either: it reads a file another account's process
     * wrote and has no way to see who holds the address. On the case roundtable #420
     * actually measured the holder was the SEAT'S OWN previous channel server after a
     * re-provision, so both tails sent the reader after a duplicate session that did not
     * exist.
     *
     * ⭐ WHY IT DOES NOT SUMMARISE THE MARKER EITHER. The marker was written by whatever
     * connector SNAPSHOT that seat is running, and this install cannot know which:
     * `_deploy_snapshot` reconciles only on a role-b run and short-circuits at
     * equal-or-newer (DL-237). A connector older than 0.9.13 writes a body naming only
     * "another session". So the remedy POINTS at the doc that owns the cause list — which is
     * the authority for those older bodies too — rather than restating a list that may not
     * match the body printed right beside it.
     *
     * Valid with an empty `$detail`: it is a sentence about the marker's existence, not
     * about its contents.
     */
    private const MARKER_TAIL = ' — a Claude Code session came up DEAF: its connector could not bind the channel';

    private const MARKER_REMEDY = 'read the reason the marker gives; for an address in use, do what the matching row of the cause table in docs/board-tools-enablement.md § Activating on a running seat says; then have the operator restart the session. A connector that binds removes the marker itself';

    /**
     * How recent a board-tools call must be to read as a session that is live NOW. A
     * judgement, not a measurement: long enough that an active seat calling the board
     * between wakes stays inside it, short enough that a session which simply ended does
     * not keep warning for long. The message prints the age, so the operator weighs it.
     */
    public const LIVE_ACTIVITY_WINDOW_SECONDS = 30 * 60;

    public function __construct(private readonly ChannelProbeEnvironment $probe) {}

    public function id(): string
    {
        return 'channel.transport';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function runFor(AgentConfig $config, CheckContext $ctx): iterable
    {
        $channel = $config->channel;
        if ($channel->socket !== null) {
            yield from $this->socketLegs($config->agentName, $channel->socket);
        } elseif ($channel->url !== null) {
            yield from $this->httpLegs($config->agentName, $channel->url);
        } else {
            // DECLARED HERE AND NOT AS ONE TRAILING LINE (card#5596): this arm's silence
            // and a clean socket leg's silence are different facts about the install, and
            // a single declaration at the end of the method would launder them into one
            // sentence that is only true of one of them.
            yield Silence::because('this agent configures neither channel.socket nor channel.url, so there is no transport to probe — an agent that needs one is reported where the push is attempted');
        }
    }

    /**
     * @return iterable<Finding|Silence>
     */
    private function socketLegs(string $name, string $socket): iterable
    {
        $dir = dirname($socket);
        $earlier = [];
        if (! is_dir($dir)) {
            $earlier[] = PathVisibility::unverifiedUnlessVisible($dir, "agent {$name}: channel.socket parent dir {$dir}")
                ?? Finding::warn("agent {$name}: channel.socket parent dir {$dir} does not exist — live-wake will silently no-op")
                    ->withRemedy("if {$dir} is the /run/user/<uid> of the account the session runs as, start the session: systemd makes that directory when the account logs in and removes it after its last logout. If the account's uid changed (a host restore) or the path is wrong, correct channel.socket in {$name}.yml")
                    ->withDetail('channel.socket may be written uid-agnostically as ${XDG_RUNTIME_DIR}/…, which expands to the runtime directory of the user that READS the config: use it only where the receiver and the session run as the same OS user');
        } elseif (! is_writable($dir)) {
            $uid = function_exists('posix_getuid') ? (string) posix_getuid() : '?';
            $earlier[] = Finding::warn("agent {$name}: channel.socket parent dir {$dir} is not writable by this user (uid {$uid}) — live-wake will fail if the receiver runs as this user")
                ->withRemedy("if this is not the receiver's user, run `sudo -u <pool user> php artisan bridge:check` to measure that one. If it is: where {$dir} names a uid the account no longer has (a host restore), correct channel.socket in {$name}.yml; where the session runs as another OS user, give the agent the loopback HTTP transport with a token instead, in {$name}.yml and in the seat's .mcp.json (docs/multi-agent.md)");
        }

        array_push($earlier, ...$this->markerLeg($name, $socket.'.FAILED'));
        yield from $earlier;

        // filetype() over a bare file_exists(): a path that is a regular file or a
        // symlink is a misconfig, not a channel, and connecting to it would report a
        // liveness verdict about the wrong thing. filetype() alone excludes BOTH because
        // it is lstat-based — it returns 'link' for a symlink, never the target's type,
        // so no separate is_link() exclusion can change this conjunction's value.
        clearstatcache(true, $socket);
        if (is_dir($dir) && file_exists($socket)
            && filetype($socket) === 'socket'
        ) {
            if ($this->probe->probe('unix://'.$socket)['connected']) {
                yield Finding::ok("agent {$name}: channel socket live — a process accepted a connection on {$socket}. That is not evidence a session is attached: verify a wake in the session per CLAUDE_DEPLOYMENT.md § Live-event path, step 2.");
            } else {
                yield Finding::warn("agent {$name}: channel socket {$socket} exists but nothing is listening (stale socket / no live session) — live-wake no-ops until a session starts")
                    ->withRemedy('if no session is running, start one with the seat\'s launcher, which removes a socket nobody listens on; a `claude` started without it cannot bind over the leftover file. If a session IS running, run `sudo -u <pool user> php artisan bridge:check` first; if the line stays, close that session and start it with the launcher')
                    ->withDetail('a user who may not open the socket gets this same line for a live one, so only a run as the receiver\'s PHP-FPM pool user settles it');
            }
        } elseif ($earlier === [] && ! file_exists($socket)) {
            // Only when nothing above already explained the missing socket: a missing or
            // unwritable dir, or a bind-FAILURE marker, is the same deaf session's cause.
            yield from $this->absentSocketLeg($name, $socket);
        }

        yield Silence::because('the socket parent dir exists and is writable and no bind-FAILURE marker is present, and EITHER something other than a socket sits at the socket path (a regular file or symlink is not a channel, so there is nothing to probe), OR nothing does and no board-tools call of the seat\'s own is on record inside the live-activity window (or that record could not be read — self::absentSocketLeg() says why that is silent) — the ordinary between-sessions state, where there is nothing wrong to report and nothing live to certify');
    }

    /**
     * The configured socket is absent — but is a session running anyway, bound somewhere
     * else? The evidence is the seat's own last board-tools call
     * ({@see SeatClientLedger::lastSeatCallAt()}): the bridge's own probe and self-cert calls
     * declare an exempt caller and never stamp it, so the routine "self-cert, then
     * bridge:check" sequence does not read as a session. A recent seat call beside an absent
     * socket is the shape of a launcher that named the channel differently from this agent's
     * config, so the connector bound a different path and the seat is deaf.
     *
     * What still reaches the stamp without a session: an operator's hand-run call that
     * declares no caller, and a session that ended inside the window. The message names both
     * rather than asserting a live seat. A session idle for longer than the window is not
     * detected — this leg stays silent there, as it always did.
     *
     * A read that throws yields nothing. The reader's causes are an unmigrated table (no call
     * can have been recorded there), an unreachable database (the database leg's one message,
     * not a second one per agent here), and a stored stamp the `datetime` cast cannot parse
     * (a row no writer here produces: `recordCall()` writes `now()`).
     *
     * @return iterable<Finding>
     */
    private function absentSocketLeg(string $name, string $socket): iterable
    {
        try {
            $lastCall = SeatClientLedger::lastSeatCallAt($name);
        } catch (Throwable) {
            return;
        }
        if ($lastCall === null) {
            return;
        }

        $age = HumanAge::secondsSince($lastCall);
        if ($age > self::LIVE_ACTIVITY_WINDOW_SECONDS) {
            return;
        }

        yield Finding::warn("agent {$name}: channel socket {$socket} does not exist, but this agent's seat made a board-tools call ".HumanAge::floored($age).' ago — a session appears to be live and its connector is not bound at the configured path, so live-wake no-ops')
            ->withRemedy("set channel.socket in {$name}.yml to the path the seat's connector binds, or start the session under the channel name this path has: the connector binds BRIDGE_CHANNEL_SOCKET when set, else \$XDG_RUNTIME_DIR/agent-webhook-bridge-channel-<BRIDGE_CHANNEL_NAME>.sock, with BRIDGE_CHANNEL_NAME defaulting to agent-webhook-bridge")
            ->withDetail('the session\'s channel name may not match this agent config (examples/channel-servers/README.md § Configuration reference). That call may also be an operator\'s hand-run board-tools call that declared no caller, or a session that has since ended: then nothing is wrong.');
    }

    /**
     * @return iterable<Finding>
     */
    private function httpLegs(string $name, string $url): iterable
    {
        $parts = parse_url($url);
        $host = is_array($parts) && isset($parts['host']) ? $parts['host'] : '127.0.0.1';
        $port = is_array($parts) && isset($parts['port']) ? (int) $parts['port'] : null;

        if ($port === null) {
            yield Finding::unvalidated("agent {$name}: channel.url {$url} has no explicit port — cannot liveness-probe the HTTP channel")
                ->withRemedy("write the port into channel.url in {$name}.yml: the seat's BRIDGE_CHANNEL_PORT, or the bridge-side port of its reverse tunnel");

            return;
        }

        $xdg = getenv('XDG_RUNTIME_DIR');
        if (! is_string($xdg) || $xdg === '') {
            yield Finding::unvalidated("agent {$name}: channel bind-FAILURE marker leg NOT RUN for the HTTP channel — XDG_RUNTIME_DIR is unset in this process, so whether the connector bound port {$port} was not checked")
                ->withRemedy("on the host the session runs on, as its OS user, look for a file agent-webhook-bridge-channel-<channel>.http-<port>.FAILED (<port> is the seat's BRIDGE_CHANNEL_PORT: {$port} unless a tunnel maps it) in \$XDG_RUNTIME_DIR, or in \$TMPDIR or /tmp where the session has no XDG_RUNTIME_DIR; the seat's launcher also prints it at the next start")
                ->withDetail('without XDG_RUNTIME_DIR there is no per-user runtime dir that could hold a marker attributable to the connector, and one in a world-writable directory proves nothing to this process. The liveness line below is unaffected.');
        } else {
            yield from $this->markerLeg($name, $xdg.'/agent-webhook-bridge-channel-'.$name.'.http-'.$port.'.FAILED');
        }

        $result = $this->probe->probe("tcp://{$host}:{$port}");
        if ($result['connected']) {
            yield Finding::ok("agent {$name}: channel HTTP endpoint live — something is listening on {$host}:{$port} (the connector, or the reverse-tunnel local end).");
        } else {
            yield Finding::warn("agent {$name}: channel HTTP endpoint {$host}:{$port} not answering".($result['error'] !== '' ? " ({$result['error']})" : '').' — no live session, or the reverse tunnel is down, so live-wake no-ops')
                ->withRemedy('start the seat\'s session; if the seat is on another host and its session is running, bring its reverse tunnel up (docs/multi-host.md); if both are up, compare the port with the seat\'s BRIDGE_CHANNEL_PORT');
        }
    }

    /**
     * ONE bind-FAILURE marker leg, for BOTH transports (card#9121). The two were
     * character-identical apart from the path they compose, so the read, the refusal
     * routing and the sentence live here once rather than in two copies free to drift
     * (canon #5); each transport still composes its OWN path, which is the only part that
     * differs between them.
     *
     * ⭐ THE READER IS {@see UntrustedPathContents}, NOT `FileContents` OR A BARE
     * `file_get_contents()`, AND THE MARKER IS THE WEAKEST PATH IN THIS FILE. `bridge:check`
     * runs as the operator — routinely root — while the marker is WRITTEN by the agent
     * account's connector, so the path lives in a directory this process does not control:
     * the socket marker sits beside the socket in the agent's runtime dir, and the HTTP
     * marker sits under `XDG_RUNTIME_DIR`. ⛔ THAT PATH USED TO FALL BACK TO `/tmp` WHEN
     * `XDG_RUNTIME_DIR` WAS UNSET, and it no longer does — see `self::httpLegs()`, which
     * refuses the leg outright there (card#9121, DL-366): a marker in a world-writable
     * directory under a predictable name has no integrity to recover by reading it more
     * carefully. The shape this replaces was `is_file()` plus an unbounded
     * `@file_get_contents()`: `is_file()` follows the link and answers about the TARGET, so
     * the marker could be a symlink to ANY regular file root can read, and the read had no
     * size bound. What the reader does NOT close is its own docblock's to state.
     *
     * ⛔ THE TWO REFUSALS DO NOT LAND ON ONE ARM, for the reason card#9037 states at the
     * `authorized_keys` leg. A path that RESOLVES TO NO FILE is ESTABLISHING, it is a strict
     * subset of `is_file() === false`, and `is_file()` false is exactly what used to yield
     * NOTHING here — so it stays nothing: THE ESTABLISHING ARM mints no finding an operator
     * did not already get. A refusal that established nothing still yields the warn, because
     * the finding is a sentence about the marker EXISTING (see self::MARKER_TAIL) and a
     * refusal is only ever raised after an `lstat` found something at the path — what it
     * loses is the DETAIL, which is the one part this run cannot attribute to the connector.
     *
     * ⚠ THE WITHHOLDING ARM IS NOT VERDICT-NEUTRAL, AND THE NARROWER CLAIM ABOVE IS THE ONLY
     * ONE THIS MIGRATION SUPPORTS. `lstat` answers about the final component; `is_file()`
     * FOLLOWED the link. So a marker that is a symlink whose chain this process cannot
     * resolve — an ancestor of the target denying traversal, or a chain past
     * `UntrustedPathContents::MAX_SYMLINK_HOPS` with neither an absence nor a loop confirmed —
     * `lstat`s fine, reaches `CHAIN_UNRESOLVABLE`, and raises a plain
     * {@see UnreadableFileException}, which yields the warn below. `is_file()` was FALSE for
     * that shape and yielded nothing. MEASURED, not reasoned: a symlink to a file under a
     * `0000` directory gives `is_file() === false` and the unresolvable-chain refusal.
     * ⛔ That new warn carries self::MARKER_TAIL, which asserts a session came up DEAF — a
     * bind failure this run has NOT established, because it never read a marker. It is
     * DISCLOSED here rather than routed away: sending `CHAIN_UNRESOLVABLE` to the silent arm
     * would soften a withholding refusal into a measurement, and re-wording or suppressing an
     * operator-facing finding changes how errors are reported, which is not this change's to
     * make. card#9121 carries it.
     *
     * ⚠ IT BOUNDS THE READ; THE ESCAPE BELOW SANITIZES THE BYTES (card#9200, DL-366). The
     * reader stops a root process consuming an unbounded file; `UntrustedText` (NAMED, not
     * `{@see}`-linked: pint rewrites a docblock FQCN into a real `use`) makes what it did
     * read safe to put on a line. ⚑ It is applied HERE, at the interpolation, and not in a
     * renderer: `findings[].message` is not a write contract — `docs/check-json-contract.md`
     * §2 says so in bold — so there is no reason to defer it to a sink, and deferring it was
     * what made the escape opt-in per call site (card#9200).
     *
     * @return iterable<Finding>
     */
    private function markerLeg(string $name, string $marker): iterable
    {
        clearstatcache(true, $marker);

        try {
            $detail = UntrustedPathContents::read($marker, "agent {$name}: channel bind-FAILURE marker");
        } catch (PathResolvesToNoFileException) {
            // MEASURED: nothing following this path reads any bytes from it. `is_file()` was
            // false for every one of these shapes too, so this arm reports what it always
            // reported — no marker.
            return;
        } catch (UnreadableFileException $e) {
            // The refusal sentence is the READER's, not a second phrasing minted here: it
            // names the path, what was refused, and that nothing this process meant to read
            // was read.
            yield Finding::warn($e->getMessage().self::MARKER_TAIL)
                ->withRemedy(self::MARKER_REMEDY)
                ->withDetail('a connector writes a plain file here: if something else is at that path, no connector wrote it, and its OS user removes it');

            return;
        }

        if ($detail === null) {
            return;
        }

        // The detail is bytes a foreign principal wrote — the connector's account owns the
        // file this process just read as the operator.
        $detail = trim($detail);
        $echo = $detail !== '' ? ' ('.UntrustedText::forOperator($detail).')' : '';

        yield Finding::warn("agent {$name}: channel bind-FAILURE marker at {$marker}".$echo.self::MARKER_TAIL)->withRemedy(self::MARKER_REMEDY);
    }
}
