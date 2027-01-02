<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Silence;
use App\Bridge\Handlers\KanbanPromoteReleasedHandler;
use App\Bridge\Support\CoordCredentialStore;
use App\Bridge\Support\Finding;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\PathVisibility;
use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\UntrustedText;
use App\Bridge\Writeback\GitHubReadClient;
use App\Bridge\Writeback\GitHubTokenFileConsumer;
use App\Bridge\Writeback\GitHubTokenResolver;
use App\Bridge\Writeback\GitHubWriteDebt;
use App\Bridge\Writeback\PrCorrelationCommenter;
use App\Bridge\Writeback\ProtocolInvalidLabeler;
use App\Bridge\Writeback\ReleaseGateHold;
use App\Bridge\Writeback\RevertSourceGuard;
use App\Bridge\Writeback\TokenFileFault;
use App\Bridge\Writeback\TokenResolution;
use App\Bridge\Writeback\TokenSource;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Can the legs that reach GitHub with ONLY a token file actually do so — per repo, with the file
 * each repo resolves? (card#11201, card#11208)
 *
 * ⭐ PER REPO, BY SOURCE (DL-456). Each switched-on leg's repos are resolved as the receiver
 * resolves them ({@see GitHubTokenResolver::resolveFor()}, never `GH_TOKEN`): the repo's
 * `write_token_path`, else the file the coord credential store names for it, else the single file.
 * Repos that resolve the SAME source share one finding (and one GitHub read), which names the
 * source, the file, and every leg and repo it serves; a repo whose source fails gets the finding
 * its problem earns. A store the bridge cannot parse, or that is outside the shape it reads, is
 * one named finding over every repo it blocks — it may map them, so the single file never stands
 * in, and the finding fails rather than passing a token the receiver would not use.
 *
 * ⭐ THE GAP THIS CLOSES. The runtime legs resolve their GitHub token from a file and from nothing
 * else — under PHP-FPM `GH_TOKEN` is absent (DL-184), and the receiver never asks for it. With no
 * usable file each one drops what it decided and logs it — nothing retries on its own, and the
 * delivery's answer does not move. The one leg that probed the file used to sit inside
 * `promote_on_release` in `WritebackMappingConfigCheck`, so an install with that switch off was
 * told nothing while every DL-390 correlation comment it decided was dropped — on a peer install
 * for weeks, and the cards it was meant to explain sat unexplained. That probe now lives here,
 * once, for every consumer (canon #5).
 *
 * ⭐ THE CONSUMERS DECLARE THEMSELVES — {@see self::CONSUMERS} is the registry, and each entry's
 * name and on/off predicate live on the consumer ({@see GitHubTokenFileConsumer}). This class
 * keeps no list of leg names or switches. `GitHubTokenFileConsumerRegistryTest` reds when a
 * class under `app/` calls `->resolveFromFile(` or `->resolveFor(` and is neither registered
 * here nor ruled CLI-only or receiver-and-CLI in that test — a lexical census, so a call it cannot spell is not in it.
 *
 * ⛔ SEVERITY — `fail` WHERE THE FILE IS PROVEN UNUSABLE FOR EVERY READER, and that is a
 * deliberate departure from the `warn` the promote-only probe carried. The comment and the label
 * are an OPERATOR's signal: a correlation comment is the only surface that says why a merge did
 * not move its card, so dropping it silently is the defect, not a degraded mode. And the comment
 * is on wherever a repo is mapped — it has no switch — so an install missing the file has a
 * broken enablement, the shape `bridge:check` fails elsewhere (a missing repo webhook, an
 * unreadable `.env` flag). Where the leg could not tell — this process may not read a file the
 * receiver's user can, or cannot see the directory, or GitHub did not answer — the line is
 * `unvalidated` and the exit code does not move: a fail there would convict a healthy install.
 *
 * ⚑ RESOLVED IS NOT USABLE. A resolved token is put to ONE read GitHub does not count against the
 * rate limit, and the answer is judged only as far as it goes: a `401` is a dead token for every
 * leg; a CLASSIC token's scopes come back in a header, and a writing leg needs `repo` (or
 * `public_repo`, for public repos only) — scope only: repo access and SAML SSO authorisation are
 * not asked, and the `ok` line says so; a fine-grained or installation token reports no
 * permissions on any read this bridge makes, so its write access is said to be UNMEASURED, by
 * name, and never passed. An EMPTY scopes header is "no scope" only on a token with a classic
 * prefix; on any other it is unmeasured too. {@see GitHubRepoAccessCheck} asks each repo's token
 * for the write itself, per repo (card#12968).
 *
 * ⚑ READ BY THIS RUN IS NOT READ BY THE RECEIVER. The file is owner-only, so this run read it as
 * its owner or as root. An answer GitHub would pass becomes `ok` only where nothing says the
 * receiver's user cannot read it, never on a root run, and never where this run could not measure
 * an identity it reads (its own euid, an owner, a mode) — `unvalidated` otherwise. An `ok` always
 * carries the disclosure that the receiver's read was not measured: ownership evidence can only
 * lower the verdict. {@see receiverRead()} owns
 * the comparison and what it cannot see. A `fail` stands as it is: it holds for every reader.
 *
 * ⚑ A STORE MISSING AT ITS DEFAULTED PATH IS A WARN, NOT A PASS (card#11619). With
 * `BRIDGE_COORD_CREDENTIALS_PATH` unset the store path is guessed from the roster's directory,
 * which is right on a solo seat and wrong on a pm install; an absent store is an empty one, so the
 * guess failing is silent everywhere else — a mapped repo with no write_token_path just resolves the single file. The
 * warn fires whether or not a leg here is switched on, because `bridge:reconcile` and the other
 * CLI GitHub reads resolve through the same store. An explicitly set path that is absent is not
 * warned: the operator named it.
 *
 * ⚑ WHAT A MISSING FILE ALREADY COST is counted where the bridge keeps it: a comment or label
 * dropped for want of a token is recorded in {@see GitHubWriteDebt} for `bridge:github-owed`.
 * That record keeps a write for its own expiry window, so an older drop is not counted, and
 * promote-on-release keeps no such record (its drop raises a durable alert instead).
 */
final class GitHubTokenFileCheck implements Check
{
    public const ID = 'github.token_file';

    /**
     * THE REGISTRY: every runtime leg that reaches GitHub with the placed token file only.
     *
     * @var list<class-string<GitHubTokenFileConsumer>>
     */
    public const CONSUMERS = [
        PrCorrelationCommenter::class,
        ProtocolInvalidLabeler::class,
        KanbanPromoteReleasedHandler::class,
        ReleaseGateHold::class,
        RevertSourceGuard::class,
    ];

    /** Per request. One request per run, so this bounds what the leg adds to `bridge:check`. */
    private const TIMEOUT_SECONDS = 10;

    /** The reason both writers record when no token file resolved — one vocabulary, asserted equal by test. */
    private const DROPPED_FOR_NO_TOKEN = PrCorrelationCommenter::REASON_TOKEN_UNRESOLVED;

    /** The finding that owns a `writeback.json` that did not load, and its fix. */
    private const WRITEBACK_ERROR = 'see the "writeback.json:" FAIL line';

    public function id(): string
    {
        return self::ID;
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function run(CheckContext $ctx): iterable
    {
        if (config('bridge.providers.github.credential_helper') !== null) {
            yield Finding::warn('github token file: BRIDGE_GITHUB_CREDENTIAL_HELPER is set and has NO effect')
                ->withRemedy('remove it from .env and run `php artisan config:cache` again if the config is cached; a repo that must not use its store key declares a write_token_path in writeback.json')
                ->withDetail('nothing runs the credential helper since DL-456, and the coord credential store is read in-process for every repo it maps (an empty value no longer keeps it out)');
        }

        $store = CoordCredentialStore::configured();
        if ($store->missingAtDefault()) {
            yield Finding::warn('github token file: '.CoordCredentialStore::SETTING." is unset and there is no coord credential store at {$store->shownPath()}, so every repo without a write_token_path falls back to the single token file, including repos the real store maps to their own key")
                ->withRemedy('set '.CoordCredentialStore::SETTING." in .env to the store's absolute path (a file the receiver's PHP-FPM pool user can read; if this install has no store, set it to {$store->shownPath()} to say so), run `php artisan config:cache` again if the config is cached, and re-run bridge:check")
                ->withDetail('the bridge looked beside BRIDGE_COORD_CONFIG_PATH, and an absent store is read as an EMPTY one. That default holds on a solo seat only — on a pm install the roster sits in the coordination repo checkout and the framework keeps the store at ~/.config/coord/credentials.ini in the coordination project\'s account');
        }

        /** @var array<string, array{repos: list<string>, writes: bool}> $enabled */
        $enabled = [];
        foreach (self::CONSUMERS as $consumer) {
            $repos = $consumer::fileTokenRepos($ctx->writeback);
            if ($repos !== []) {
                $enabled[$consumer::fileTokenLeg()] = ['repos' => $repos, 'writes' => $consumer::fileTokenWrites() !== []];
            }
        }

        $resolver = $ctx->writebackUnread
            ? GitHubTokenResolver::forUnreadWriteback(self::WRITEBACK_ERROR)
            : GitHubTokenResolver::forWriteback($ctx->writeback);

        if ($enabled === []) {
            if ($ctx->writebackUnread) {
                $single = $resolver->resolveFromFile();
                yield Finding::unvalidated($single->ok()
                    ? "github token file: a token file resolves ({$single->source}), and writeback.json did not load (".self::WRITEBACK_ERROR.'), so whether a leg switched on by writeback.json needs it — and whether it can serve that leg — was NOT determined'
                    : "github token file: {$single->problem}, and writeback.json did not load (".self::WRITEBACK_ERROR.'), so whether this install needs the file was NOT determined');
            }
            yield Silence::because('no leg that reaches GitHub with a token file is switched on — nothing on this install would put one to use');

            return;
        }

        foreach (self::bySource($resolver, $enabled) as [$resolution, $legs]) {
            yield $resolution->ok() ? $this->usability($resolution, (string) $resolution->path, $legs) : $this->unresolved($resolution, $legs);
        }
        if ($ctx->writebackUnread) {
            yield Finding::unvalidated('github token file: writeback.json did not load ('.self::WRITEBACK_ERROR.'), so whether a leg switched on by writeback.json needs a token file on this install — and which file each of its repos would use — was NOT determined');
        }

        yield from $this->dropsOwed($enabled);
    }

    /**
     * Each switched-on repo resolved as the receiver resolves it, grouped by the outcome: repos that
     * share a source share one finding and one GitHub read, and a problem is grouped by its text,
     * which names the repo wherever the repo's own source failed.
     *
     * @param  array<string, array{repos: list<string>, writes: bool}>  $enabled
     * @return list<array{0: TokenResolution, 1: array<string, array{repos: list<string>, writes: bool}>}>
     */
    private static function bySource(GitHubTokenResolver $resolver, array $enabled): array
    {
        $groups = [];
        foreach ($enabled as $leg => $declared) {
            foreach ($declared['repos'] as $repo) {
                $resolution = $resolver->resolveFor($repo);
                $key = serialize([$resolution->ok(), $resolution->ok() ? $resolution->source : $resolution->problem]);
                $groups[$key] ??= [$resolution, []];
                $groups[$key][1][$leg] ??= ['repos' => [], 'writes' => $declared['writes']];
                $groups[$key][1][$leg]['repos'][] = $repo;
            }
        }

        return array_values($groups);
    }

    /**
     * No token resolved for these repos and at least one leg needs it.
     *
     * @param  array<string, array{repos: list<string>, writes: bool}>  $enabled
     */
    private function unresolved(TokenResolution $resolution, array $enabled): Finding
    {
        $legs = self::describe($enabled);
        $path = $resolution->path;
        $shown = PastedSecretShape::displayPathSetting((string) $path);
        $owner = self::requiredOwner($resolution->sourceKind);
        if ($resolution->fileFault === TokenFileFault::Unreadable) {
            $remedy = match (true) {
                $resolution->sourceKind === TokenSource::TokenFile => SecretFile::unreadableRemedy($owner),
                $resolution->storeKey === null && $resolution->sourceKind === TokenSource::Store => 're-run bridge:check as the user the receiver runs as; if that user cannot read the store either, set '.CoordCredentialStore::SETTING.' in .env to a store that user owns and run `php artisan config:cache` again if the config is cached',
                // The resolver has already seen that the required owner owns this file.
                default => SecretFile::permsRemedy((string) $path).", or, if it already has that mode, re-run bridge:check as {$owner}",
            };

            return Finding::unvalidated("github token file: {$resolution->problem} — THIS process could not read it, so whether {$legs} can reach GitHub was NOT determined")
                ->withRemedy($remedy)
                ->withDetail('a read this process could not make says nothing about the user the receiver runs as');
        }
        if ($resolution->fileFault === TokenFileFault::Undetermined) {
            return Finding::unvalidated("github token file: {$resolution->problem} — so whether {$legs} can reach GitHub was NOT determined");
        }
        if ($resolution->fileFault === TokenFileFault::Absent && $path !== null) {
            $unseen = PathVisibility::unverifiedUnlessVisible($path, "github token file at {$shown}");
            if ($unseen !== null) {
                return $unseen;
            }
        }

        $writing = self::writing($enabled);
        $scope = $writing === [] ? '' : ' with Issues and Pull requests WRITE for '.self::describe($writing);
        $then = $writing === []
            ? ', then re-run bridge:check'
            : ', then run `php artisan bridge:github-owed --fix` to make the comments and labels already owed';
        [$why, $remedy] = match (true) {
            $resolution->sourceKind === TokenSource::TokenFile => [
                'no write_token_path and no coord credential store entry covers these repos, so they reach GitHub with the single token file and nothing else',
                "place a token{$scope} at {$shown} (chmod 600, owned by {$owner}), or map the repos in the coord credential store",
            ],
            $resolution->sourceKind === TokenSource::WriteTokenPath && ($path === null || $resolution->fileFault === TokenFileFault::Misconfigured) => [
                'these legs reach GitHub with no token for this repo',
                GitHubTokenResolver::writeTokenPathRemedy('the repo', $scope, $owner),
            ],
            $resolution->sourceKind === TokenSource::WriteTokenPath => [
                'these legs reach GitHub with this file and nothing else',
                "place a token{$scope} at {$shown} (chmod 600, owned by {$owner}), or remove the repo's write_token_path from writeback.json",
            ],
            $resolution->fileFault === TokenFileFault::Misconfigured => [
                'the single token file does not stand in for a repo the store may map; these legs reach GitHub with no token',
                'correct what this error names (the coord credential store, its setting, or the token file it points to)',
            ],
            default => [
                'the single token file does not stand in for a repo the store maps; these legs reach GitHub with no token',
                "place the token{$scope} at {$shown} (chmod 600, owned by {$owner}), or correct the pointer in the coord credential store, or ".self::ownTokenFile(),
            ],
        };
        if ($resolution->fileFault === TokenFileFault::InsecurePermissions) {
            $remedy = SecretFile::permsRemedy((string) $path);
        }

        return Finding::fail("github token file: {$resolution->problem}, so these are INERT on this install: {$legs}")
            ->withRemedy($remedy.$then)
            ->withDetail("{$why}. Each GitHub request they decide is dropped and logged, and nothing retries it on its own.");
    }

    /**
     * Who has to own a source's token file. The resolver refuses a file a `write_token_path` or a
     * store key names unless its owner also owns the file that names it.
     */
    private static function requiredOwner(TokenSource $kind): string
    {
        return match ($kind) {
            TokenSource::WriteTokenPath => "the config dir's owner, who must be the user the receiver runs as",
            TokenSource::Store => "the store's owner, who must be the user the receiver runs as",
            default => 'the user the receiver runs as',
        };
    }

    /**
     * A token file resolved: can it serve the legs? One read, judged only as far as it answers, and
     * the receiver's own read of the file judged by {@see receiverRead()}.
     *
     * @param  array<string, array{repos: list<string>, writes: bool}>  $enabled
     */
    private function usability(TokenResolution $resolution, string $path, array $enabled): Finding
    {
        $source = (string) $resolution->source;
        [$receiverMayRead, $evidence, $measure] = $this->receiverRead($path, $resolution->sourceKind);
        $reader = $receiverMayRead ? "{$evidence}: {$measure}." : "{$evidence}.";
        $then = $receiverMayRead ? '' : "; {$measure}";
        try {
            $scopes = (new GitHubReadClient((string) $resolution->token, self::TIMEOUT_SECONDS))->oauthScopes();
        } catch (RequestException $e) {
            $status = $e->response->status();
            if ($status === 401) {
                return Finding::fail("github token file: GitHub REFUSES the token in {$source} (HTTP 401 — expired or revoked), so these are INERT on this install: ".self::describe($enabled))
                    ->withRemedy('replace the token, then re-run bridge:check');
            }

            return Finding::unvalidated("github token file: GitHub answered HTTP {$status} to a read made with the token in {$source}, so whether it can serve ".self::describe($enabled).' was NOT measured')
                ->withRemedy('re-run bridge:check'.$then)
                ->withDetail("this is not evidence the token is bad. {$reader}");
        } catch (Throwable $e) {
            return Finding::unvalidated("github token file: could NOT reach GitHub to try the token in {$source} (".UntrustedText::forOperator(RedactedErrorText::of($e)).'), so whether it can serve '.self::describe($enabled).' was NOT measured')
                ->withRemedy('re-run bridge:check once api.github.com is reachable'.$then)
                ->withDetail("this is not evidence the token is bad. {$reader}");
        }

        $writing = self::writing($enabled);
        if ($writing === []) {
            return $this->passUnlessUnread($receiverMayRead, $evidence, $measure, "GitHub accepts the token in {$source} for ".self::describe($enabled).' — no leg here writes, so its write access is not asked.');
        }
        $writers = self::describe($writing);
        $ownFile = $resolution->sourceKind === TokenSource::Store ? ' (if that store key must stay read-only, '.self::ownTokenFile().' instead)' : '';
        $unmeasured = match (true) {
            $scopes === null => "the token is not a classic one (GitHub's answer carries no X-OAuth-Scopes)",
            $scopes === [] && ! self::isClassic((string) $resolution->token) => "GitHub's answer names no scope and the token carries no classic-token prefix (`ghp_` or `gho_`), so that is not read as a classic token with no scope",
            default => null,
        };
        if ($unmeasured !== null) {
            return Finding::unvalidated("github token file: write scope UNMEASURED — GitHub accepts the token in {$source}, but this run could not tell whether it has the WRITE rights {$writers} need")
                ->withRemedy('check on GitHub that the token has Issues and Pull requests WRITE on those repos; `php artisan bridge:github-owed` lists what was refused'.$then)
                ->withDetail("without Issues and Pull requests WRITE, GitHub refuses every write 403. {$unmeasured}, and no read this bridge makes reports a fine-grained or installation token's own permissions, so this line stays for such a token. {$reader}");
        }
        /** @var list<string> $scopes */
        $carried = $scopes === [] ? 'no scope at all' : 'scopes: '.UntrustedText::forOperator(implode(', ', $scopes));
        if (in_array('repo', $scopes, true)) {
            return $this->passUnlessUnread($receiverMayRead, $evidence, $measure, "the classic token in {$source} carries the `repo` scope, which {$writers} need to write (scope only; repo access and SSO authorisation not measured).");
        }
        if (in_array('public_repo', $scopes, true)) {
            return Finding::warn("github token file: the classic token in {$source} carries `public_repo` and not `repo` ({$carried}), so {$writers} can write on a PUBLIC repo only — on a private one GitHub refuses every write 403")
                ->withRemedy('add the `repo` scope if any of those repos is private'.$ownFile.$then)
                ->withDetail($reader);
        }

        return Finding::fail("github token file: the classic token in {$source} carries neither `repo` nor `public_repo` ({$carried}), so GitHub refuses every comment and label it would write — INERT on this install: {$writers}")
            ->withRemedy('replace it with a token carrying `repo`'.$ownFile.', then run `php artisan bridge:github-owed --fix`');
    }

    /**
     * The one way an answer GitHub would pass becomes a finding: `ok` only where nothing says the
     * receiver's user cannot read the file, `unvalidated` otherwise.
     */
    private function passUnlessUnread(bool $receiverMayRead, string $evidence, string $measure, string $measured): Finding
    {
        return $receiverMayRead
            ? Finding::ok("github token file: {$measured} {$evidence}: {$measure}.")
            : Finding::unvalidated("github token file: NOT established that the receiver can read it — {$evidence}")
                ->withRemedy($measure)
                ->withDetail("what this run did measure: {$measured}");
    }

    /**
     * Can the RECEIVER's user read the token file this run read? Not by reading it: the file is
     * owner-only (`SecretFile` refuses any group or world bit), so this run read it because it is
     * the file's owner or root, and neither says who the receiver runs as.
     *
     * ⛔ THE INFERENCE ONLY DOWNGRADES. Ownership never establishes the read — it cannot see an ACL,
     * an `open_basedir` or a service-unit sandbox — so every pass carries the not-measured
     * disclosure, matching owners included, and ownership evidence can only lower the verdict.
     *
     * ⭐ THE COMPARISON IS WITH THE OWED GITHUB-WRITE RECORD — or its lock
     * ({@see GitHubWriteDebt::ownedFiles()}, the entries the receiver opens) — and ONLY where its
     * state dir is writable by its owner alone and that owner also owns the record. The receiver
     * must write in that dir, and nobody but the dir's owner (or root) can create a file there, so
     * the record's owner is then the receiver's user, and a token file another user owns is one the
     * receiver most likely cannot read. The record alone is not enough:
     * {@see GitHubWriteDebt::writerRefusal()} cannot refuse the FIRST write of an absent record by
     * a non-root user other than the receiver's (`StateWriterRefusal`'s docblock says so), and
     * `bridge:replay --force` reaches that write as the operator — so in a group-writable state dir
     * the operator can own the record. Neither the state dir's owner alone nor `storage/logs` is
     * used for the same reason: either may be group-writable by design (docs/multi-agent.md). A
     * root-owned record is no witness — root is never the receiver's user.
     *
     * ⛔ AN IDENTITY THIS RUN CANNOT MEASURE IS NEVER EVIDENCE. A null `euid()` (no posix
     * extension) is not "not root", and a null `ownerOf()` on the token, the state dir or a present
     * record file is not "no owner": each is `unvalidated`, never a pass. Only a MEASURED absence
     * (no state dir, no record) reaches the disclosure a non-root run passes on.
     *
     * ⛔ A ROOT RUN NEVER PASSES. Root traverses a root-owned `0700` directory above a token the
     * receiver cannot reach, so even matching owners do not establish the receiver's read there.
     *
     * ⛔ A STATE DIR THIS RUN CANNOT TRAVERSE answers the question the other way: the receiver writes
     * there, so a run that cannot see in is not the receiver's user.
     *
     * Returns [whether a pass may stand, what this run found, what to do about it]. A pass may
     * stand for a non-root run that finds no owner mismatch, and what it found always says what
     * was not measured, as `agent.kanban_user_roster` does.
     *
     * @return array{0: bool, 1: string, 2: string}
     */
    private function receiverRead(string $path, TokenSource $source): array
    {
        $identity = app(ProcessIdentity::class);
        $name = fn (int $uid): string => $identity->accountName($uid) ?? "uid {$uid}";
        $measure = "run `sudo -u <pool user> php artisan bridge:check` to measure the receiver's PHP-FPM pool user";
        $tokenOwner = $identity->ownerOf($path);
        $shown = PastedSecretShape::displayPathSetting($path);
        $euid = $identity->euid();

        if ($tokenOwner === 0) {
            return [false, "{$shown} is owned by root, which the receiver never runs as, and a token file is readable by its owner alone — so the receiver cannot read it", self::ownershipStep($source, 'chown it to the user the receiver runs as').", then {$measure}"];
        }
        if ($tokenOwner === null) {
            return [false, "this run could not read the owner of {$shown}, so whether the receiver's user owns it was NOT measured", $measure];
        }
        $stateDir = dirname(GitHubWriteDebt::path());
        if (! PathVisibility::ancestorIsTraversable(GitHubWriteDebt::path())) {
            return [false, "this run cannot see into {$stateDir}, where the receiver writes its state, so it does not run as the receiver's user, and reading a token file it owns says nothing about whether the receiver can", $measure];
        }
        if ($euid === null) {
            return [false, 'this run could not identify its own user (no posix extension), so whether it is root — which reads any file — was NOT measured, and its read says nothing about the user the receiver runs as', $measure];
        }
        [$kind, $file, $owner] = self::receiverOwnedRecord($identity, $stateDir);
        if ($kind === 'unknown') {
            return [false, "{$file}, so whether the owed-writes record there is evidence of the receiver's user was NOT measured", $measure];
        }
        if ($kind === 'evidence' && $owner !== $tokenOwner) {
            /** @var string $file */
            /** @var int $owner */
            return [false, "{$shown} is owned by {$name($tokenOwner)}, but {$file} — in a state dir only {$name($owner)} can write, where the receiver must write — is owned by {$name($owner)}, and a token file is readable by its owner alone, so the receiver most likely cannot read it", self::ownershipStep($source, "chown it to {$name($owner)} if that is the user the receiver runs as").", then {$measure}"];
        }
        if ($euid === 0) {
            return [false, 'this run is root, which reads any file, so its read says nothing about the user the receiver runs as', $measure];
        }

        return [true, "Whether the receiver's PHP-FPM pool user can read it was not measured", 'run `sudo -u <pool user> php artisan bridge:check`'];
    }

    /** The fix that leaves a store key's file, which other programs read too, as it is. */
    private static function ownTokenFile(): string
    {
        return 'give each of these repos a write_token_path in writeback.json that names a token file (chmod 600) owned by '.self::requiredOwner(TokenSource::WriteTokenPath);
    }

    /**
     * How the receiver comes to read a file its user does not own. Only the single token file may
     * change its owner alone: the resolver would refuse the other two ({@see requiredOwner()}).
     */
    private static function ownershipStep(TokenSource $kind, string $chown): string
    {
        return match ($kind) {
            TokenSource::WriteTokenPath => "if the config dir's owner is not the user the receiver runs as, remove the repo's write_token_path from writeback.json so that the repo uses the coord credential store or the single token file (a chown of this file alone makes the bridge refuse it)",
            TokenSource::Store => "if the store's owner is not the user the receiver runs as, ".self::ownTokenFile().' (a chown of this file alone makes the bridge refuse it)',
            default => $chown,
        };
    }

    /**
     * Is there an owed-writes record whose owner is evidence of the receiver's user — a non-root
     * owner that also owns `$stateDir`, a dir no group or other user can write? Its only use is
     * the owner-mismatch downgrade.
     *
     * ⛔ THREE ANSWERS, NOT TWO. `evidence` (the file and its owner); `none`, a MEASURED absence —
     * the state dir or the record is not there, or the dir is group/other-writable or root-owned,
     * so its record proves nothing; and `unknown` (the second element is the clause), where a
     * present dir or file answered no mode or owner. The caller has already established that this
     * run can traverse to the state dir, so "not there" is a conclusion, not blindness; and an
     * unknown is never folded into `none`, which a non-root run passes on (with the disclosure).
     *
     * @return array{0: 'evidence'|'none'|'unknown', 1: ?string, 2: ?int}
     */
    private static function receiverOwnedRecord(ProcessIdentity $identity, string $stateDir): array
    {
        clearstatcache(true, $stateDir);
        if (! is_dir($stateDir)) {
            return ['none', null, null];
        }
        $perms = @fileperms($stateDir);
        $dirOwner = $identity->ownerOf($stateDir);
        if ($perms === false || $dirOwner === null) {
            return ['unknown', "this run could not read the mode or owner of {$stateDir}", null];
        }
        if (($perms & 0o022) !== 0 || $dirOwner === 0) {
            return ['none', null, null];
        }
        foreach (GitHubWriteDebt::ownedFiles() as $file => $receiverOpens) {
            if (! $receiverOpens) {
                continue;
            }
            $owner = $identity->ownerOf($file);
            if ($owner === null) {
                clearstatcache(true, $file);
                if (file_exists($file)) {
                    return ['unknown', "this run could not read the owner of {$file}", null];
                }

                continue;
            }
            if ($owner === $dirOwner) {
                return ['evidence', $file, $dirOwner];
            }
        }

        return ['none', null, null];
    }

    /**
     * Only a prefix CLASS is read, never the token: `ghp_` is a classic personal access token and
     * `gho_` an OAuth app token, the two GitHub reports scopes for. A pre-2021 classic token has no
     * prefix and so reads as unmeasured — the safe direction.
     */
    private static function isClassic(string $token): bool
    {
        return str_starts_with($token, 'ghp_') || str_starts_with($token, 'gho_');
    }

    /**
     * The writes this install already decided and did not make for want of a token file, from the
     * record `bridge:github-owed` reads.
     *
     * @param  array<string, array{repos: list<string>, writes: bool}>  $enabled
     * @return iterable<Finding>
     */
    private function dropsOwed(array $enabled): iterable
    {
        if (self::writing($enabled) === []) {
            return;
        }
        $unseen = PathVisibility::unverifiedUnlessVisible(GitHubWriteDebt::path(), 'github token file: the record of GitHub writes this install owes, at '.GitHubWriteDebt::path().',');
        if ($unseen !== null) {
            yield $unseen;

            return;
        }
        try {
            $owed = GitHubWriteDebt::owed();
        } catch (Throwable $e) {
            yield Finding::unvalidated('github token file: could NOT read the record of GitHub writes this install owes ('.RedactedErrorText::of($e).'), so the writes a missing token file already cost were NOT counted')
                ->withRemedy('run `php artisan bridge:github-owed`, which names the cause');

            return;
        }
        $dropped = array_values(array_filter($owed, fn (array $row): bool => $row['reason'] === self::DROPPED_FOR_NO_TOKEN));
        if ($dropped === []) {
            return;
        }
        $days = intdiv(GitHubWriteDebt::EXPIRY_SECONDS, 86400);
        yield Finding::warn('github token file: '.count($dropped).' GitHub write(s) decided since '.$dropped[0]['first_failed_at']
            .' were NOT made because no token file resolved')
            ->withRemedy('put a usable token file in place, then run `php artisan bridge:github-owed --fix` (without `--fix` it lists them)')
            ->withDetail("the record keeps a write for {$days} days, so an older drop is not counted here");
    }

    /** @param  array<string, array{repos: list<string>, writes: bool}>  $legs */
    private static function describe(array $legs): string
    {
        $parts = [];
        foreach ($legs as $name => $leg) {
            $parts[] = "{$name} on ".implode(', ', $leg['repos']);
        }

        return implode('; ', $parts);
    }

    /**
     * @param  array<string, array{repos: list<string>, writes: bool}>  $legs
     * @return array<string, array{repos: list<string>, writes: bool}>
     */
    private static function writing(array $legs): array
    {
        return array_filter($legs, fn (array $leg): bool => $leg['writes']);
    }
}
