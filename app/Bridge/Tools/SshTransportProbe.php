<?php

namespace App\Bridge\Tools;

use App\Bridge\ClientUpdate\ExemptCaller;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Support\UntrustedText;

/**
 * The offline SSH-transport pinned-line + sshd-posture probe for `bridge:check`
 * (Finding D, card 4952). Every assertion is OUTCOME-based and fails SAFE:
 *
 *  - The pinned `authorized_keys` line for an ssh agent must (exactly-once) force
 *    `bridge:tools-call --agent=<X>` and DENY pty + all forwarding (asserted via the
 *    {@see AuthorizedKeysLine} last-writer-wins capability model, never a `restrict`
 *    keyword match). On a FIPS seat its key algorithm must be FIPS-approved (an
 *    ed25519 key would never authenticate ⇒ FAIL).
 *  - The `authorized_keys` PATHS are resolved from the Match-resolved `sshd -T` when this
 *    process can run it. `sshd -T` needs root (it loads host private keys); run
 *    unprivileged, the path falls back to the account's assumed default, so any verdict
 *    drawn there may be about the WRONG FILE — it reports UNVERIFIED + the
 *    `sudo bridge:check` cert step (F1 + DR2-3), NEVER a false OK and NEVER a hard fail
 *    (new-surface installs stay exit-0 with a loud line, not a CI red).
 *    PLURAL, and every token expanded: `AuthorizedKeysFile` names a whitespace-separated
 *    LIST (the OpenSSH default is two files) and accepts `%%`, `%h`, `%u` and `%U`. The
 *    pinned line may sit in ANY of them, so all are read; an absent line is only the
 *    authoritative "not wired" FAIL when every one of them was actually consulted, and
 *    an entry this run cannot resolve or read is named rather than skipped (card#8976).
 *    ⭐ AND THAT NAMING HAPPENS BESIDE A LINE THAT *WAS* FOUND TOO (card#8976 r3): finding
 *    the line needs one file, concluding it is the only one sshd honours needs the set, so
 *    the certifying arm keeps its verdict and discloses what it did not cover.
 *    ⭐ CONSULTED, not present: a file that is NOT THERE gives sshd no keys, so it counts
 *    toward that population — the FAIL is withheld only for an entry this run could not
 *    RESOLVE or could not LOOK AT ({@see AuthorizedKeysRead}). Reading a missing file as an
 *    unread one made the FAIL unreachable on the OpenSSH default, whose second file is
 *    absent on essentially every host.
 *    ⭐ FILES, not path strings: two entries can name ONE file (a symlinked or hard-linked
 *    `authorized_keys2`, or one file spelled two ways), and every claim here — the
 *    population, the list printed, the COUNT the ambiguity FAIL is taken on — is about
 *    files, so they are deduplicated by {@see SshProbeEnvironment::fileIdentity()} before
 *    anything is read. Keyed by the string, one physical line counted once per spelling and
 *    the ambiguity FAIL fired on an install that had exactly one (card#8976 r2).
 *    (THERE IS NO sshd-POSTURE LEG. An earlier revision of this docblock described a
 *    required `PasswordAuthentication no` check; card#5091 RETIRED that leg — the
 *    account-level drop-in it certified locked out an operator sharing the ssh account —
 *    and left this text behind. The forced-command key is the sole boundary.)
 *
 * Emits {@see Finding}s over the shared {@see Severity} vocabulary;
 * only `fail` flips `bridge:check`'s exit. It constructs **Ok/Fail/Unvalidated** today and
 * NO `warn` at all — a statement about these legs, not a constraint on the vocabulary. The
 * UNVERIFIED legs above were the open question {@see Severity} used to name; DL-251 settled
 * it and swept them, because a leg that could not read the file, or read the wrong one,
 * did not answer its own question. ABSENT pinned line at an ASSUMED (non-authoritative)
 * path ⇒ `unvalidated` (the AuthorizedKeysFile may be relocated); a PRESENT-BUT-BAD line,
 * or an absent line at an AUTHORITATIVE (root-resolved) path THE RUN CONSULTED IN FULL,
 * ⇒ `fail` (DR2-3b — the qualification is the paragraph above, and it is not a footnote:
 * an authoritative path whose population this run only PARTLY consulted reports
 * `unvalidated`, because the line may be in the part it never saw).
 */
final class SshTransportProbe
{
    /**
     * How many BYTES of the matched line's key-algorithm field an operator message may
     * echo. {@see self::keyAlgorithmForMessage()} owns the reason it is bounded at all.
     * The figure is DERIVED, not picked: the longest key type OpenSSH defines is
     * `sk-ecdsa-sha2-nistp256-cert-v01@openssh.com` — 43 ASCII bytes (`ssh -Q key`,
     * OpenSSH 9.6p1) — so 64 cannot truncate a real algorithm name, only a field that is
     * carrying something else.
     */
    private const KEY_ALGORITHM_ECHO_MAX = 64;

    private const FORCED_COMMAND_ONLY = 'on that host, make sure that the authorized_keys line of this key forces `bridge:tools-call --agent=<name>`, and that nothing else prints before it (a shell startup file of that account, a PHP warning); then re-run this probe';

    /**
     * @param  ?string  $sshAccount  the OS account the SSH forced command runs as
     *                               (board_tools.ssh_account). Null ⇒ the invoking
     *                               run-user (byte-identical to pre-4977).
     */
    public function __construct(private SshProbeEnvironment $env, private ?string $sshAccount = null) {}

    /**
     * The OS account the forced command runs as — what sshd posture and
     * authorized_keys must be certified against. Defaults to the invoking run-user.
     */
    public function forcedCommandAccount(): string
    {
        return $this->sshAccount ?? $this->env->runUser();
    }

    /**
     * The forced-command account's home (for the default authorized_keys path + %h).
     *
     * The `?? ''` narrows the un-lookup-able account back to the phantom-home value, and is
     * never reached with it: {@see self::configuredAccountUnresolved} returns a finding for
     * exactly that state and every caller of this method sits behind that early return.
     */
    private function forcedCommandHome(): string
    {
        return $this->sshAccount !== null
            ? ($this->env->homeForUser($this->sshAccount) ?? '')
            : $this->env->runUserHome();
    }

    /**
     * A CONFIGURED ssh_account whose home does not resolve cannot be certified — every
     * account-dependent leg would otherwise build a phantom path from an empty home (e.g.
     * `/.ssh/authorized_keys`) and mis-certify against it. Gated strictly on a non-null
     * sshAccount: the unset fallback (runUserHome, which can also be '') keeps its
     * pre-4977 non-authoritative behavior, untouched — that arm now reports `unvalidated`
     * rather than `warn` (DL-251), which is a severity change and not a behavior one.
     *
     * TWO CAUSES, TWO SEVERITIES (DL-259, card#5698). Both block certification, so both
     * report; they differ in what this run is entitled to say about WHY:
     *   - the account database answered "no such account" ⇒ a MEASURED config fault, and
     *     the `fail` is earned exactly as before;
     *   - this process cannot look accounts up at all (no posix_getpwnam) ⇒ nothing was
     *     measured, and the old code spent that as the same accusation — hard-failing
     *     `bridge:check` over a perfectly valid account on any host without the extension.
     *     That is limb (a) of {@see Severity}'s rule, so it is `unvalidated`.
     */
    private function configuredAccountUnresolved(string $agentName): ?Finding
    {
        if ($this->sshAccount === null) {
            return null;
        }

        $home = $this->env->homeForUser($this->sshAccount);
        if ($home === null) {
            return Finding::unvalidated("board_tools.ssh_account '{$this->sshAccount}' could NOT be resolved: this PHP process has no posix_getpwnam, so the SSH transport is left uncertified")
                ->withRemedy('make posix_getpwnam available to the command-line PHP (enable its posix extension, or take the function out of disable_functions), then re-run bridge:check')
                ->withDetail('without it this run cannot look OS accounts up at all and never consulted the account database — whether the account exists is UNKNOWN and its absence is NOT a conclusion this run may draw');
        }
        if ($home === '') {
            return Finding::fail("board_tools.ssh_account '{$this->sshAccount}' does not resolve to an OS account on this host — the SSH transport cannot be certified")
                ->withRemedy("set board_tools.ssh_account in {$agentName}.yml to the account the forced command runs as (the user in the seat's ssh target; `getent passwd` lists the accounts of this host), then re-run bridge:check")
                ->withDetail('an account that has no home directory reads the same');
        }

        return null;
    }

    /**
     * @return list<Finding>
     */
    public function probePinnedLine(string $agentName): array
    {
        if (($unresolved = $this->configuredAccountUnresolved($agentName)) !== null) {
            return [$unresolved];
        }

        $findings = [];
        [$paths, $authoritative, $unresolvable] = $this->authorizedKeysPaths();

        // ⭐ THREE OUTCOMES PER FILE, NOT TWO (card#8976 r2). A file that is NOT THERE was
        // consulted — it supplies sshd no keys, so the absence it leaves is ESTABLISHED and
        // the authoritative FAIL below is earned. Only a file this run could not LOOK at
        // leaves the population incomplete. {@see AuthorizedKeysRead} owns the distinction;
        // collapsing it made `$unreadable` non-empty on every OpenSSH default install
        // (`.ssh/authorized_keys2` is absent on essentially every host), which put the
        // exit-code-bearing FAIL out of reach exactly where it was needed.
        /** @var array<string, string> $read  path => text, for the files that carried one */
        $read = [];
        /** @var list<string> $consulted every path whose contribution this run established */
        $consulted = [];
        /** @var list<string> $unreadable every path this run could not look at at all */
        $unreadable = [];
        foreach ($paths as $path) {
            $result = $this->env->readAuthorizedKeys($path);
            if (! $result->consulted) {
                $unreadable[] = $path;

                continue;
            }
            $consulted[] = $path;
            if ($result->text !== null) {
                $read[$path] = $result->text;
            }
        }

        if ($consulted === []) {
            // NOT ONE FILE ANSWERED, so there is no population to draw an absence over at
            // all — this arm reports the READ, where every arm below reports the LINE. An
            // UNRESOLVABLE entry is not a file this run may report on (it does not know its
            // path), and `$unresolvable` is non-empty only on the root-resolved branch, so
            // the non-authoritative arm is always the one assumed default path.
            $findings[] = $authoritative
                ? Finding::unvalidated("no authorized_keys file could be consulted for agent {$agentName}: this run ".$this->unconsulted($unreadable, $unresolvable).', so the pinned line is UNVERIFIED')
                    ->withRemedy(self::lookByHand($agentName))
                    ->withDetail('its absence is NOT a conclusion this run may draw')
                : Finding::unvalidated('could not read '.implode(' ', $unreadable)." (assumed default; the AuthorizedKeysFile may be relocated), so the pinned line for agent {$agentName} is UNVERIFIED")
                    ->withRemedy($this->resolvePathsRemedy($agentName));

            return $findings;
        }

        /** @var list<array{path: string, line: AuthorizedKeysLine}> $matches */
        $matches = [];
        foreach ($read as $path => $content) {
            foreach (AuthorizedKeysLine::parseFile($content) as $l) {
                if ($l->forcesToolsCallFor($agentName)) {
                    $matches[] = ['path' => $path, 'line' => $l];
                }
            }
        }

        if ($matches === []) {
            return [$this->absentLine($agentName, $paths, $authoritative, $consulted, $unreadable, $unresolvable)];
        }
        if (count($matches) > 1) {
            $in = implode(' ', array_values(array_unique(array_map(fn (array $m) => $m['path'], $matches))));
            $findings[] = Finding::fail("more than one authorized_keys line forces bridge:tools-call --agent={$agentName} (in {$in}) — ambiguous: sshd honours whichever matches first")
                ->withRemedy('a person leaves exactly one line, the one that holds the key the seat uses: `ssh-keygen -lf <file>` prints the fingerprint of each key in an authorized_keys file, and of the seat\'s own .pub file on the seat. If two seats share this agent name, give one of them its own agent first')
                ->withDetail('a line that is left over keeps its key authorized');

            return $findings;
        }

        $line = $matches[0]['line'];
        $foundIn = $matches[0]['path'];
        if (! $line->deniesShellAndForwarding()) {
            $granted = implode(', ', $line->grantedCapabilities());
            $findings[] = Finding::fail("the pinned line for agent {$agentName} still grants: {$granted} (found in {$foundIn}), so its key opens more than the board tools")
                ->withRemedy('a person adds `no-pty,no-agent-forwarding,no-X11-forwarding,no-port-forwarding` at the END of that line\'s options, before the key type, and leaves the command and the key as they are; then re-run bridge:check')
                ->withDetail('the forced command must deny pty + agent/X11/port-forwarding. The last option that names a capability wins, and that list works on a FIPS seat too');
        } else {
            $findings[] = Finding::ok("the pinned line for agent {$agentName} forces bridge:tools-call and denies pty + all forwarding (found in {$foundIn})");
        }

        // ⭐ THE MATCH ARMS' POPULATION IS AS INCOMPLETE AS THE ABSENCE ARM'S (card#8976 r3).
        // Finding the line needs ONE file; concluding it is the ONLY one sshd honours needs
        // the set. Decision 4b's own security argument is about the SECOND line: an account
        // whose other file carries a forced-command line for this agent granting pty or
        // forwarding is a state sshd honours, and dropping `$unreadable`/`$unresolvable` here
        // ships exactly the `ok` that argument calls WRONG — with the file unreadable rather
        // than merely unread, which is less knowable, not more. It does NOT withhold the
        // verdict (what was read WAS read, and `unvalidated` moves no exit code): it says,
        // beside it, what the verdict does not cover.
        if ($unreadable !== [] || $unresolvable !== []) {
            $findings[] = Finding::unvalidated("the pinned line for agent {$agentName} was found in {$foundIn}, but this run ".$this->unconsulted($unreadable, $unresolvable))
                ->withRemedy(self::lookByHand($agentName))
                ->withDetail('sshd reads every file it names, so a second forced-command line for this agent may sit in one of those and grant what this one denies. The other lines about this agent\'s pin cover only what was read');
        }

        if ($this->env->fipsEnabled()) {
            $findings[] = $this->fipsKey($agentName, $line, $foundIn);
        }

        return $findings;
    }

    /**
     * No file this run read forces the command for this agent.
     *
     * @param  list<string>  $paths
     * @param  list<string>  $consulted
     * @param  list<string>  $unreadable
     * @param  list<string>  $unresolvable
     */
    private function absentLine(string $agentName, array $paths, bool $authoritative, array $consulted, array $unreadable, array $unresolvable): Finding
    {
        // ABSENCE is a claim about the WHOLE set of files sshd consults for this
        // account, so one file this run could not LOOK AT (or an entry it could not
        // resolve) unmakes it — the line may be in exactly that one. Root-ness makes
        // the PATHS authoritative; it does not make a partial search complete.
        // ⛔ A file that was not THERE does not unmake it, and reading it as though it
        // did is what put this FAIL out of reach on the two-file OpenSSH default: sshd
        // takes no keys from a file that does not exist, so that file is searched, and
        // the search over it came back empty.
        if ($unreadable !== [] || $unresolvable !== []) {
            return Finding::unvalidated("no authorized_keys line forces bridge:tools-call --agent={$agentName} — in the files this run consulted; it ".$this->unconsulted($unreadable, $unresolvable).', so this is UNVERIFIED, not absent')
                ->withRemedy(self::lookByHand($agentName))
                ->withDetail('consulted: '.implode(' ', $consulted).'. This run did NOT consult every file sshd names for that account, and the line may be in one of those');
        }

        return $authoritative
            ? Finding::fail("no authorized_keys line forces bridge:tools-call --agent={$agentName} at ".implode(' ', $paths).' — the ssh transport for this agent is not wired')
                ->withRemedy($this->sshAccount === null
                    ? $this->nameTheAccount($agentName).'re-run bridge:check: without it a run as root looks at the files of root'
                    : "run `php artisan bridge:provision-tools --agent={$agentName}` as the bridge's user and follow the steps it prints (a person pins the key)")
                ->withDetail("the pin step writes to the account's ~/.ssh/authorized_keys. If sshd reads only other files for that account (the ones named above), a person moves the line there; if its AuthorizedKeysFile is `none`, no key can log in until that setting is changed for the account")
            : Finding::unvalidated("no authorized_keys line forces bridge:tools-call --agent={$agentName} at ".implode(' ', $paths).' (assumed default; may be at a relocated AuthorizedKeysFile) — UNVERIFIED')
                ->withRemedy("if this seat was never set up for ssh, follow the steps `php artisan bridge:provision-tools --agent={$agentName}` prints; if it was, ".$this->resolvePathsRemedy($agentName));
    }

    /**
     * How to make this run's paths the ones sshd reads. ⚠ The account has to be named first: with
     * no `ssh_account` a run as root takes root for the forced-command account and reads ITS files.
     */
    private function resolvePathsRemedy(string $agentName): string
    {
        $account = $this->sshAccount === null ? $this->nameTheAccount($agentName) : '';

        return $account.($this->env->isRoot()
            ? 'correct what makes `sshd -T` fail or name no AuthorizedKeysFile (run it as root), then re-run bridge:check as root'
            : 'run `sudo php artisan bridge:check`, and give any file that run created in storage/ back to the receiver\'s user');
    }

    private function nameTheAccount(string $agentName): string
    {
        return "set board_tools.ssh_account in {$agentName}.yml to the account the forced command runs as (the user in the seat's ssh target), then ";
    }

    /** For a file or an entry that a run as root could not consult: no re-run reads it, so a person looks. */
    private static function lookByHand(string $agentName): string
    {
        return "a person looks in what this run could not consult for a line that forces bridge:tools-call --agent={$agentName}: over all the files sshd reads for that account there must be exactly one, and it must deny pty and all forwarding";
    }

    /** Whether a FIPS sshd accepts the pinned key. */
    private function fipsKey(string $agentName, AuthorizedKeysLine $line, string $foundIn): Finding
    {
        $algorithm = $this->keyAlgorithmForMessage($line->keyAlgorithm);
        if (! $line->keyAlgorithmIsFipsApproved()) {
            return Finding::fail("FIPS mode is enabled but the pinned key for agent {$agentName} is {$algorithm} — a FIPS sshd rejects it")
                ->withRemedy("on the seat, make a key pair with `ssh-keygen -t ecdsa -b 256 -N '' -f <new key file>`; run STEP 1 of `php artisan bridge:provision-tools --agent={$agentName}` there with `--ssh-key <new key file>` added; then a person removes the old line from {$foundIn} and pins the new public key with the steps that follow")
                ->withDetail('the private key stays on the seat. Without --ssh-key, STEP 1 keeps a key file that is already there');
        }

        return Finding::ok("the pinned key for agent {$agentName} ({$algorithm}) is FIPS-approved");
    }

    /**
     * The opt-in `--probe-tools-ssh=<user@host>` LIVE leg: round-trip a real
     * `board_my_cards` over ssh (the forced command runs server-side) and assert
     * reachable → JSON-clean stdout → ok:true → the returned scope header identifies
     * a configured ssh agent (the same observable `--probe-tools` uses).
     * The header is what the answering agent is CONFIGURED for — an identity echo
     * that certifies which agent this key resolved to, never a reading of the rows;
     * BoardToolsScopeHeader owns both spellings of it (DL-302), and both the ok line
     * and the mismatch tail name WHICH spelling this responder answered under — the
     * ssh target is a REMOTE install, so this line is the only place the version skew
     * the fallback tolerates is observable at all (card#7325, DL-304).
     *
     * @param  list<array{agent: string, board_id: ?int, swimlane_id: ?int}>  $expectedScopes
     * @return list<Finding>
     */
    public function probeLive(string $target, array $expectedScopes): array
    {
        // card#11283: a target whose configured ssh agents are ALL scope-less cannot be sent
        // board_my_cards — it would be refused `not_served` — so it gets the write-nothing CI
        // probe instead. A mixed set keeps board_my_cards: its scope header is the only identity
        // echo there is, and a `not_served` answer to it (exit 1) is itself the news that the
        // pinned key resolved to a scope-less agent, which is followed up below.
        $scopeless = array_values(array_filter($expectedScopes, static fn (array $s): bool => $s['board_id'] === null));
        if ($scopeless !== [] && count($scopeless) === count($expectedScopes)) {
            return $this->probeLiveScopeless($target, $scopeless);
        }
        // Declared a probe (card#10567 B4), so the fleet ledger keeps the seat's own report of its client.
        $r = $this->env->sshRoundTrip($target, (string) json_encode(ExemptCaller::probeBody()));
        // A `not_served` refusal is a 422, which the forced command exits 1 with — so it is read
        // BEFORE the exit gate, or a scope-less pin on a mixed bridge would read as unreachable.
        if ($r['exit'] === 1 && $scopeless !== []) {
            $refusal = json_decode($r['stdout'], true);
            if (is_array($refusal) && ($refusal['reason'] ?? null) === 'not_served') {
                return $this->probeLiveScopeless($target, $scopeless);
            }
        }
        if ($r['exit'] !== 0) {
            // ⛔ ESCAPED AT THE INTERPOLATION (card#9200, DL-366). Everything this leg
            // echoes below crossed the wire from a REMOTE host: its stderr, its stdout, and
            // the `error` string inside its envelope are bytes THAT host chose, and each was
            // being interpolated verbatim into a line on the operator's terminal.
            return [$this->roundTripFailed($target, '', $r)];
        }

        $decoded = json_decode($r['stdout'], true);
        if (! is_array($decoded) || ! array_key_exists('ok', $decoded)) {
            return [Finding::fail("ssh {$target}: stdout is not a clean board-tools JSON envelope, so what answered is not the board-tools command alone")
                ->withRemedy(self::FORCED_COMMAND_ONLY)
                ->withDetail('got: '.UntrustedText::forOperator(substr(trim($r['stdout']), 0, 200)))];
        }
        if ($decoded['ok'] !== true) {
            $error = is_string($decoded['error'] ?? null) ? $decoded['error'] : 'unknown';

            return [Finding::fail("ssh {$target}: board_my_cards did not succeed (error: ".UntrustedText::forOperator($error).')')
                ->withRemedy('on that host, run `php artisan bridge:check` in the bridge install that answers, and correct what it reports for this error')];
        }

        $result = $decoded['result'] ?? null;
        $header = BoardToolsScopeHeader::read(is_array($result) ? $result : []);
        $gotBoard = $header->boardId;
        $gotSwimlane = $header->swimlaneId;
        foreach ($expectedScopes as $scope) {
            if ($gotBoard === $scope['board_id'] && $gotSwimlane === $scope['swimlane_id']) {
                return [Finding::ok("ssh {$target}: board_my_cards ok; window scoped to board {$gotBoard} / swimlane {$gotSwimlane} (matches agent {$scope['agent']}). The scope header is an identity echo — matching it certifies that this pinned key resolved to THAT agent, not that the bridge-side lane filter ran (config matching config is true whatever the rows held); the measured half is the response's own board_id/board_observed. ".$header->boardSpelling->note())];
            }
        }

        return [Finding::fail("ssh {$target}: IDENTITY MISMATCH — board_my_cards answered for board=".($gotBoard ?? 'null').' swimlane='.($gotSwimlane ?? 'null').' which matches no configured ssh agent')
            ->withRemedy($header->boardSpelling->mismatchRemedy(
                credentialFix: 'on that host, look for a mis-pinned key or a stale forced-command --agent: the line that holds this key must name the agent you mean. If it does, compare that agent\'s board_id and swimlane_id there with the ones here, and correct the wrong one',
                routeFix: "check what {$target}'s forced command actually ran, and make it `bridge:tools-call`",
            ))
            ->withDetail($header->boardSpelling->mismatchCause('the pinned key')
                .($header->boardSpelling === ScopeHeaderSpelling::Absent ? ' A relay, or any JSON responder that is not board_my_cards, answers a probe exactly this way.' : '')
                .' It says nothing about the bridge-side lane filter, which this response has no observable for. '.$header->boardSpelling->note())];
    }

    /**
     * The round trip did not complete, or the command on the other side exited non-zero. Exit 255 has
     * two causes that the code cannot tell apart: ssh itself failed, or PHP died of a fatal error on the
     * other host, whose status ssh passes on. Stderr usually tells which, and it can be empty. Every
     * other code was returned by the remote command, or by this host when it could not start ssh.
     *
     * @param  array{exit: int, stdout: string, stderr: string}  $r
     */
    private function roundTripFailed(string $target, string $probe, array $r): Finding
    {
        $stderr = trim($r['stderr']);

        return Finding::fail("ssh {$target} exited {$r['exit']}{$probe} — ".($r['exit'] === 255 ? 'ssh could not connect or log in, or PHP stopped with a fatal error on that host' : 'the forced command failed, or ssh did not run here'))
            ->withRemedy($r['exit'] === 255
                ? 'act on the error in the detail. A PHP error, or no error text at all: run `php artisan bridge:check` in the bridge install on that host, and correct what it reports or stops on. `Permission denied`: run this probe as the user, and on the machine, that holds the agent\'s pinned key (BRIDGE_TOOLS_SSH_KEY names the key file); do not copy the key and do not pin a second one. `Host key verification failed`: a person compares the host\'s key fingerprint with the one its administrator gives, and only then puts it in known_hosts; a changed host key can be an attack, so never switch the check off. Any other ssh error: correct the host, the port or the network'
                : 'if the error in the detail is about ssh on this machine (not found, timed out), correct that; if not, run `php artisan bridge:check` in the bridge install on that host and read that bridge\'s log')
            ->withDetail('stderr: '.($stderr === '' ? '(empty)' : UntrustedText::forOperator($stderr)));
    }

    /**
     * Every file sshd consults for this account, and whether that set is authoritative.
     * ⭐ Once each: it is a set of FILES, not of entries — {@see self::oneEntryPerFile()}.
     *
     * `AuthorizedKeysFile` names a LIST (`man 5 sshd_config`: *"Multiple files may be
     * listed, separated by whitespace"*, and the OpenSSH DEFAULT is the two-file
     * `.ssh/authorized_keys .ssh/authorized_keys2`), so the singular reading this
     * replaced made the root run's authoritative absent-line FAIL a claim about a
     * SUBSET — a line pinned in the second file was reported as "not wired" (card#8976).
     *
     * The third slot is the entries that could NOT be resolved to a path (see
     * {@see self::expandTokens()}); each is already rendered with its reason, because
     * the caller's only honest use for them is to name them.
     *
     * @return array{0: list<string>, 1: bool, 2: list<string>} [paths, authoritative, unresolvable entries]
     */
    private function authorizedKeysPaths(): array
    {
        if ($this->env->isRoot()) {
            // Resolve the AuthorizedKeysFile from the forced-command account's
            // Match-resolved config; unset ⇒ null (the global config, byte-identical
            // to pre-4977 which passed no -C).
            $cfg = $this->env->sshdEffectiveConfig($this->sshAccount);
            if ($cfg !== null) {
                $resolved = $this->extractAuthorizedKeysFiles($cfg);
                if ($resolved !== null) {
                    return [$this->oneEntryPerFile($resolved[0]), true, $resolved[1]];
                }
            }
        }

        return [[$this->homePrefix().'/.ssh/authorized_keys'], false, []];
    }

    /**
     * ⭐ ONE ENTRY PER FILE, NOT PER SPELLING (card#8976 r2). Two `AuthorizedKeysFile`
     * entries may name ONE file — `.ssh/authorized_keys2` symlinked or hard-linked to
     * `.ssh/authorized_keys`, or the same file spelled two ways — and every claim below
     * this line is a claim about FILES: the population the absent-line FAIL is drawn over,
     * the list it prints, and above all the count the ambiguity FAIL is taken on. Left
     * keyed by the path string, ONE physical line was counted once per spelling and
     * *"more than one authorized_keys line forces …; leave exactly one"* failed, exit 1,
     * an install that has exactly one — the very false-FAIL class this card exists to
     * remove, minted by its own fix, with a remedy the operator cannot follow.
     *
     * The RAW spelling of the first entry naming each file survives, because it is what the
     * operator has to go and edit; {@see SshProbeEnvironment::fileIdentity()} is compared
     * and never printed. Entries this run cannot resolve to a file compare by their
     * normalised path, so two spellings of one ABSENT file can survive as two — harmless
     * (an absent file contributes no line to count), and the arm that would print both
     * names one file that is not there twice rather than accusing over a line that exists.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function oneEntryPerFile(array $paths): array
    {
        $seen = [];
        $perFile = [];
        foreach ($paths as $path) {
            $identity = $this->env->fileIdentity($path);
            if (isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;
            $perFile[] = $path;
        }

        return $perFile;
    }

    /**
     * The forced-command account's home AS A PATH PREFIX — trailing slashes stripped, so a
     * `pw_dir` carrying one (`/home/agent/`) yields one spelling and not two.
     *
     * ⛔ IT IS ONE PRIMITIVE BECAUSE BOTH ARMS ASK ONE QUESTION (card#8976 r2): what does
     * this home JOIN to a separator. The relative-entry arm stripped and the `%h` expansion
     * did not, so on such an account `%h/.ssh/authorized_keys` and `.ssh/authorized_keys` —
     * the same file, and a spelling pair the OpenSSH default and a hand-written config
     * commonly mix — resolved to two different strings for it.
     * {@see self::oneEntryPerFile()} makes that harmless where it lands; two arms
     * disagreeing about one home directory is the defect underneath, and it would have kept
     * minting spellings for anything else that compares them. ⚠ It is the JOIN that is
     * normalised and never the home itself — `{@see self::expandTokens()}` uses this only
     * where the entry supplies the separator, because `%h` followed by anything else is a
     * concatenation and stripping there would name a DIFFERENT file.
     */
    private function homePrefix(): string
    {
        return rtrim($this->forcedCommandHome(), '/');
    }

    /**
     * @return ?array{0: list<string>, 1: list<string>} [paths, unresolvable entries], or
     *                                                  null when the config names no directive
     */
    private function extractAuthorizedKeysFiles(string $sshdConfig): ?array
    {
        foreach (preg_split('/\n/', $sshdConfig) ?: [] as $line) {
            if (preg_match('/^\s*authorizedkeysfile\s+(.+)$/i', $line, $m) !== 1) {
                continue;
            }

            $entries = array_values(array_filter(preg_split('/\s+/', trim($m[1])) ?: [], fn (string $e) => $e !== ''));
            if ($entries === []) {
                return null;
            }

            $paths = [];
            $unresolvable = [];
            foreach ($entries as $entry) {
                ['path' => $expanded, 'reason' => $reason] = $this->expandTokens($entry);
                if ($expanded === null) {
                    $unresolvable[] = "`{$entry}` ({$reason})";

                    continue;
                }
                // sshd: "After expansion, AuthorizedKeysFile is taken to be an absolute
                // path or one relative to the user's home directory." `~` is NOT a token.
                $paths[] = str_starts_with($expanded, '/')
                    ? $expanded
                    : $this->homePrefix().'/'.$expanded;
            }

            return [$paths, $unresolvable];
        }

        return null;
    }

    /**
     * Expand the four tokens `man 5 sshd_config` documents for `AuthorizedKeysFile`
     * (`%%`, `%h`, `%u`, `%U`) — or REFUSE, carrying the reason with it, when this run
     * cannot. The refusal is the point: a token nobody expanded must not silently become
     * part of a path this probe then certifies against, and the reason travels with it so
     * the finding can name a specific cause instead of re-deriving a plausible one.
     *
     * SINGLE-PASS by construction (a scan, not `str_replace`): a chained replace expands
     * the `%h` that `%%h` — a literal `%h` — leaves behind, and would send the probe at
     * the home directory when sshd reads a file called `%h`.
     *
     * @return array{path: string, reason: null}|array{path: null, reason: string}
     */
    private function expandTokens(string $entry): array
    {
        $out = '';
        for ($i = 0, $len = strlen($entry); $i < $len; $i++) {
            if ($entry[$i] !== '%') {
                $out .= $entry[$i];

                continue;
            }

            $token = $i + 1 < $len ? $entry[$i + 1] : '';
            switch ($token) {
                case '%':
                    $out .= '%';
                    break;
                case 'h':
                    // ⚠ THE STRIP IS THE JOIN'S, NOT THE HOME'S, and the condition is the
                    // difference between a spelling and a FILE. `%h/` + a home ending in
                    // `/` is one file spelled with a doubled slash, so the entry's own `/`
                    // is the separator and the home's is dropped — which is exactly what
                    // the relative-entry arm does with the same home. `%h` followed by
                    // anything else is a CONCATENATION (sshd substitutes `pw_dir`
                    // verbatim): stripping there would resolve `%hfoo` under `/home/a/` to
                    // `/homefoo` instead of `/home/a/foo` — a different file, read as
                    // absent, and an authoritative "not wired" FAIL over a file sshd never
                    // consults. That is the defect class this card exists to remove, so
                    // the normalisation stops where it stops being one.
                    $out .= ($entry[$i + 2] ?? '') === '/'
                        ? $this->homePrefix()
                        : $this->forcedCommandHome();
                    break;
                case 'u':
                    $out .= $this->forcedCommandAccount();
                    break;
                case 'U':
                    $uid = $this->env->uidForUser($this->forcedCommandAccount());
                    if ($uid === null) {
                        return ['path' => null, 'reason' => 'the numeric uid of account `'.$this->forcedCommandAccount().'` could not be established here, so %U cannot be expanded'];
                    }
                    $out .= (string) $uid;
                    break;
                default:
                    // A token this probe does not know, or a trailing bare `%`. sshd
                    // refuses to start on one, so this is a shape that should not reach a
                    // running host — but it is external input, and reading it as "probably
                    // a literal" would build a path nobody verified.
                    return ['path' => null, 'reason' => $token === ''
                        ? 'it ends in a bare `%`, which names no token'
                        : "`%{$token}` is not one of the %%, %h, %u and %U that sshd_config documents for AuthorizedKeysFile, so this run cannot say what path sshd resolves it to"];
            }
            $i++;
        }

        // Only reachable from a `%h`/`%u` that expanded to nothing — the unset-account
        // fallback tolerates an empty run-user home (a CONFIGURED account that does not
        // resolve is refused earlier, by configuredAccountUnresolved()). Prefixing an
        // empty expansion would build `/` and certify against the filesystem root.
        return $out === ''
            ? ['path' => null, 'reason' => 'it expands to an empty path — the home directory of account `'.$this->forcedCommandAccount().'` is not known here']
            : ['path' => $out, 'reason' => null];
    }

    /**
     * The operator-facing account of what this run did NOT consult, by name. Both lists
     * can be non-empty at once and they are different claims — one is a file whose path
     * is known and whose contents are not, the other an entry whose path is not known.
     *
     * @param  list<string>  $unreadable
     * @param  list<string>  $unresolvable
     */
    private function unconsulted(array $unreadable, array $unresolvable): string
    {
        $parts = [];
        if ($unreadable !== []) {
            $parts[] = 'could not read '.implode(' ', $unreadable);
        }
        if ($unresolvable !== []) {
            $parts[] = 'could not resolve the AuthorizedKeysFile entry '.implode(', ', $unresolvable);
        }

        return implode(', and ', $parts);
    }

    /**
     * The matched line's key-algorithm field, QUOTED AND BOUNDED for an operator message.
     *
     * ⛔ THIS IS THE ONE PIECE OF `authorized_keys` CONTENT ANY MESSAGE HERE ECHOES, and it
     * is NOT a whitespace-bounded token: {@see AuthorizedKeysLine} splits the first field on
     * UNQUOTED whitespace, so a `"`-quoted field carries the rest of that line's text into
     * this string at whatever length the file gives it. Every other value these findings
     * print is a path, a raw `AuthorizedKeysFile` entry or a capability keyword. Bounding it
     * is what keeps the FIPS sentence readable — and the stated scope of what these arms
     * echo true — under a hostile line; a real algorithm name (`ssh-ed25519`,
     * `ecdsa-sha2-nistp256`, `rsa-sha2-512`) is far inside the limit, so nothing an operator
     * has to act on is ever cut.
     *
     * ⚠ `mb_strcut`, not `substr`: the bound is a BYTE budget, and a raw byte cut can split
     * a multi-byte character. ⛔ THE CONSEQUENCE HERE IS QUIET CORRUPTION, NOT A FAILED
     * RENDER, and the difference is which renderer receives it — `CheckJsonRenderer`
     * (NAMED rather than `{@see}`-linked; pint would import it) encodes with
     * `JSON_INVALID_UTF8_SUBSTITUTE`, so a split character is replaced with U+FFFD, in
     * silence, inside the one field an operator is being asked to act on.
     * {@see BoardMyCardsTool} states the LOUDER version of this for its own byte cap — a
     * failed encode for the whole response — and that consequence belongs to ITS renderer,
     * which sets no substitute flag. It is not this one's, and reading it across was wrong.
     *
     * ⛔ THE TOKEN IS ESCAPED HERE (card#9200, DL-366). The bytes are foreign for the reason
     * DL-363 established about this file: `authorized_keys` lives under the INSPECTED
     * account's home, so that account chose them, and `bridge:check` reads it routinely as
     * root. The echo cap bounds the LENGTH; it validates no shape, so an ESC or a bidi
     * override in the algorithm token reached the terminal intact. ⚑ The cut is taken on the
     * RAW field and the escape applied to the cut, in that order: the cap is a bound on what
     * the FILE held, and measuring it on an escaped string would report a 43-byte algorithm
     * name as truncated because one `\x{202E}` renders eight wide. The `unknown` arm echoes
     * nothing foreign and is escaped nowhere.
     */
    private function keyAlgorithmForMessage(?string $algorithm): string
    {
        if ($algorithm === null) {
            return '`unknown`';
        }

        $cut = mb_strcut($algorithm, 0, self::KEY_ALGORITHM_ECHO_MAX, 'UTF-8');
        $echo = '`'.UntrustedText::forOperator($cut).'`';

        return $cut === $algorithm ? $echo : $echo.' (truncated)';
    }

    /**
     * The live leg for a scope-less agent (card#11283): one `ci_await_cancel` on a head nobody
     * awaits, which writes nothing. ⚠ IT CERTIFIES LESS THAN THE SCOPED LEG: a CI tool answers
     * with no identity echo, so a success proves the pinned key reached a live door serving the
     * CI tools — not WHICH of `$scopeless` it resolved to.
     *
     * @param  list<array{agent: string, board_id: ?int, swimlane_id: ?int}>  $scopeless
     * @return list<Finding>
     */
    private function probeLiveScopeless(string $target, array $scopeless): array
    {
        $r = $this->env->sshRoundTrip($target, (string) json_encode(ExemptCaller::scopelessProbeBody()));
        if ($r['exit'] === 1) {
            $refusal = json_decode($r['stdout'], true);
            if (is_array($refusal) && ($refusal['reason'] ?? null) === 'not_served') {
                // The door is live and the key resolved, to an agent not served the CI tools
                // (`ci_tools: false`, on a scope-less block or on a mis-pinned scoped one).
                return [Finding::fail("ssh {$target}: the door answered, but ci_await_cancel was refused not_served — the agent behind the pinned key is not served the CI tools")
                    ->withRemedy('on that host, check which agent this key is pinned to (`--agent=` in its authorized_keys line) and correct it if it is the wrong one; if it is the right one and should have the CI tools, remove `ci_tools: false` from its board_tools block')
                    ->withDetail("its block sets ci_tools: false. bridge:check's `ci_tools:` lines (the ci_tools.agent check) show each agent's served set")];
            }
        }
        if ($r['exit'] !== 0) {
            return [$this->roundTripFailed($target, ' on the scope-less (ci_await_cancel) probe', $r)];
        }
        $decoded = json_decode($r['stdout'], true);
        if (! is_array($decoded) || ($decoded['ok'] ?? null) !== true || ! is_array($decoded['result'] ?? null) || ! array_key_exists('cancelled', $decoded['result'])) {
            return [Finding::fail("ssh {$target}: the scope-less probe's ci_await_cancel did not answer as one, so what answered is not the board-tools command alone")
                ->withRemedy(self::FORCED_COMMAND_ONLY)
                ->withDetail('got: '.UntrustedText::forOperator(substr(trim($r['stdout']), 0, 200)))];
        }
        $agents = implode(', ', array_map(static fn (array $s): string => $s['agent'], $scopeless));

        return [Finding::ok("ssh {$target}: ci_await_cancel ok (scope-less, CI tools only; nothing written). A CI tool carries no identity echo, so this certifies a live door serving the CI tools, not which of [{$agents}] the pinned key resolved to.")];
    }
}
