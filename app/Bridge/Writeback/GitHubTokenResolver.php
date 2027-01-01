<?php

namespace App\Bridge\Writeback;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Exceptions\InsecureSecretPermsException;
use App\Bridge\Support\CoordCredentialStore;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\PathHelper;
use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\TokenPath;
use Throwable;

/**
 * Resolves the GitHub token for a repo — the ONE resolver every bridge leg that reaches GitHub uses:
 * the receiver's writes (the DL-390 correlation comment, the DL-408 label), promote-on-release, and
 * the CLI commands (`bridge:reconcile` among them). So `bridge:check` and the code it vouches for
 * cannot disagree about which token a repo gets (DL-185, DL-456).
 *
 * Precedence (per repo, most specific first — DL-456, card#11208):
 *   1. the repo's own `write_token_path` in `writeback.json` — for a repo whose store key is
 *      deliberately read-only. A PATH, never a copy. Authoritative: missing/blank fails loud, and
 *      so does a value `WritebackConfig` refused (neither absolute nor `~/…`) — for that repo only.
 *   2. the coord credential store, read in-process ({@see CoordCredentialStore}):
 *      `[git-credential-map]` routes the repo to a key, `[github] <key>_file` names the file.
 *      A MAPPED repo whose file is missing, blank, unreadable or misdeclared fails loud — it never
 *      falls through to the single file, which may belong to another owner (a fine-grained PAT
 *      covers one). A store that is present and unreadable or unparseable resolves nothing for any
 *      repo, because it may map the repo.
 *   3. the single file: `providers.github.token_path` (authoritative within this leg: missing or
 *      blank fails loud), else the conventional `<secret_dir>/github/token`.
 *   4. `GH_TOKEN` — ONLY for a caller of `resolveForCli()` (the artisan commands), and only when no
 *      source above applies. The receiver never asks: under PHP-FPM it is absent anyway, and a
 *      shell `bridge:replay` must resolve the token the receiver would.
 *
 * Nothing here spawns a process or reads `$COORD_CREDENTIALS`. A `~/` path expands against the home
 * the account database gives the process's user, with `HOME` only as the fallback
 * ({@see PathHelper::expandUser()}), so the receiver and a shell running as that user get one answer
 * for one install. A problem names its source ({@see TokenSource}) and carries a
 * {@see TokenFileFault}; a resolved token carries the source and the file it was read from. Never
 * throws.
 */
final class GitHubTokenResolver
{
    private bool $writebackLoaded = false;

    private ?WritebackConfig $writeback = null;

    private ?string $writebackFault = null;

    private ?CoordCredentialStore $store = null;

    /** @var array<string, TokenResolution> memoized per (runtime|cli, RAW repo key). */
    private array $memo = [];

    /**
     * A resolver over an already-loaded `writeback.json` (null: this install has none), so a
     * command that loaded it does not load it twice and resolves against the copy it acts on. The
     * plain constructor loads `writeback.json` itself, on first use.
     */
    public static function forWriteback(?WritebackConfig $writeback): self
    {
        $resolver = new self;
        $resolver->writebackLoaded = true;
        $resolver->writeback = $writeback;

        return $resolver;
    }

    /** A resolver for a run whose `writeback.json` did not load: no repo's override is known. */
    public static function forUnreadWriteback(string $why): self
    {
        $resolver = new self;
        $resolver->writebackLoaded = true;
        $resolver->writebackFault = $why;

        return $resolver;
    }

    /**
     * The token for a repo, any spelling: the store is asked with the spelling `writeback.json`
     * uses for it where it maps the repo, because `[git-credential-map]` is case-sensitive.
     * What the RECEIVER resolves: no `GH_TOKEN`. A shell `bridge:replay` must resolve the token the
     * receiver would, so every runtime leg calls this and nothing else.
     */
    public function resolveFor(string $repo): TokenResolution
    {
        return $this->memo['runtime:'.$repo] ??= $this->resolve($repo, false);
    }

    /**
     * What an artisan command resolves: {@see resolveFor()} plus the `GH_TOKEN` leg. A SEPARATE
     * method, not a flag, so a lexical guard can key on the name — a positional `true` is not
     * something a scan can tell from any other argument.
     */
    public function resolveForCli(string $repo): TokenResolution
    {
        return $this->memo['cli:'.$repo] ??= $this->resolve($repo, true);
    }

    /**
     * The fix for a repo whose own `write_token_path` gave it no usable token, as a clause a
     * message continues ("…, or remove it"): no other source stands in for such a repo, so pointing
     * the operator at the store or `GH_TOKEN` would not help. `$tokenScope` continues "a token
     * file" with what the token must be able to do; `$owner` may add to who has to own it, never
     * change it. Never prints the configured value.
     */
    public static function writeTokenPathRemedy(string $repo, string $tokenScope = '', string $owner = "the config dir's owner"): string
    {
        return "set {$repo}'s write_token_path in writeback.json to the absolute path of a token file{$tokenScope} (chmod 600, owned by {$owner}), or remove it";
    }

    /**
     * {@see writeTokenPathRemedy()} when `$repo` declares a `write_token_path`, valid or refused, so
     * that is the only source it reads; null when it declares none or `writeback.json` did not load.
     */
    public function writeTokenPathRemedyFor(string $repo, string $tokenScope = ''): ?string
    {
        $this->loadWriteback();
        $mapping = $this->writeback?->mappingFor($repo);
        if ($mapping === null || ($mapping->writeTokenPath === null && $mapping->writeTokenPathRefusal === null)) {
            return null;
        }

        return self::writeTokenPathRemedy($repo, $tokenScope);
    }

    /**
     * What a fix that has the operator give `$repo` a token must also say: the repo resolves one token
     * for every leg, so a token chosen for `$adds` alone takes the other legs' rights away. It names no
     * list of those rights, because which ones are needed depends on the legs switched on.
     */
    public static function givenTokenNote(string $repo, string $adds): string
    {
        return "The bridge uses one token for all its GitHub work on {$repo}: the one you give must keep every right the current one has, and add {$adds}. The next bridge:check names rights it finds missing on the \"github repo access\" line. A person places the token at a terminal, never an agent";
    }

    private function resolve(string $repo, bool $ambient): TokenResolution
    {
        $this->loadWriteback();
        if ($this->writebackFault !== null) {
            return TokenResolution::problem("writeback.json did not load ({$this->writebackFault}), so whether {$repo} declares a write_token_path was NOT determined, and no other source stands in for it", TokenFileFault::Undetermined, TokenSource::WriteTokenPath);
        }
        $configured = $this->writeback?->configuredRepoFor($repo) ?? $repo;

        // 1: the repo's own override.
        $mapping = $this->writeback?->mappingFor($repo);
        if ($mapping?->writeTokenPathRefusal !== null) {
            return TokenResolution::problem("{$mapping->writeTokenPathRefusal}. {$configured} resolves no GitHub token until it is fixed: no other source stands in for a repo that declares its own", TokenFileFault::Misconfigured, TokenSource::WriteTokenPath);
        }
        $override = $mapping?->writeTokenPath;
        if ($override !== null) {
            try {
                $override = PathHelper::expandUser($override, 'write_token_path');
            } catch (ConfigException $e) {
                return TokenResolution::problem(RedactedErrorText::of($e).". {$configured} resolves no GitHub token until it is fixed: no other source stands in for a repo that declares its own", TokenFileFault::Undetermined, TokenSource::WriteTokenPath);
            }
            $configDir = rtrim((string) config('bridge.config_dir'), '/');
            if (($refusal = $this->ownerRefusal($override, "write_token_path for {$configured}", $configured, $configDir === '' ? null : app(ProcessIdentity::class)->ownerOf($configDir), "the config dir {$configDir}", "the config dir's owner", TokenSource::WriteTokenPath)) !== null) {
                return $refusal;
            }

            return $this->readTokenFile($override, TokenSource::WriteTokenPath, "write_token_path for {$configured} (".PastedSecretShape::displayPathSetting($override).')', "the write_token_path writeback.json declares for {$configured}") ?? self::unplacedProblem($override, "the write_token_path writeback.json declares for {$configured}", TokenSource::WriteTokenPath);
        }

        // 2: the store.
        $store = $this->store ??= CoordCredentialStore::configured();
        if (! $store->readable()) {
            return TokenResolution::problem(
                $store->faultClause().', so which repos it maps was NOT determined, and the single token file does not stand in for a repo it may map',
                $store->fault === CoordCredentialStore::UNREADABLE ? TokenFileFault::Unreadable : TokenFileFault::Misconfigured,
                TokenSource::Store,
                $store->path,
            );
        }
        $route = $store->routeFor($configured);
        if ($route !== null) {
            return $this->resolveStoreKey($store, $configured, $route['key'], $route['matched']);
        }

        // 3: the single file.
        if (($file = $this->resolveFileLeg()) !== null) {
            return $file;
        }
        $path = $this->tokenPath();
        [$fault, $clause] = self::unplaced($path);

        // 4: GH_TOKEN, for a caller that asked.
        if ($ambient) {
            $env = $this->envToken();
            if ($env !== null) {
                return TokenResolution::resolved($env, 'GH_TOKEN', TokenSource::Ambient);
            }

            return TokenResolution::problem("no github token: {$clause}, no [git-credential-map] entry for {$configured}, and GH_TOKEN is unset", $fault, TokenSource::TokenFile, $path);
        }

        return TokenResolution::problem("no github token file: {$clause}", $fault, TokenSource::TokenFile, $path);
    }

    /**
     * The single file ONLY — what `bridge:check` asks about when it knows of no repo to resolve for
     * (its `writeback.json` did not load). The override stays authoritative. Never throws.
     */
    public function resolveFromFile(): TokenResolution
    {
        if (($file = $this->resolveFileLeg()) !== null) {
            return $file;
        }
        $path = $this->tokenPath();
        [$fault, $clause] = self::unplaced($path);

        return TokenResolution::problem("no github token file: {$clause}", $fault, TokenSource::TokenFile, $path);
    }

    /**
     * A repo the store maps: its key's file, or a problem naming the key. Never the single file.
     *
     * ⛔ THE FILE MUST BELONG TO THE STORE'S OWNER. The store lives in the coordination project's
     * account, and `bridge:check` may run as root: without this rule the store's owner would choose
     * a file root opens and sends to GitHub as a bearer token.
     */
    private function resolveStoreKey(CoordCredentialStore $store, string $repo, string $key, string $matched): TokenResolution
    {
        return $this->readStoreKey($store, $repo, $key, $matched)->withStoreKey($key);
    }

    private function readStoreKey(CoordCredentialStore $store, string $repo, string $key, string $matched): TokenResolution
    {
        $label = 'store key '.PastedSecretShape::displayName($key)." ([git-credential-map] {$matched})";
        [$path, $undetermined, $why] = $store->tokenFileFor($key);
        if ($path === null) {
            return TokenResolution::problem("{$label} for {$repo}: {$why}. Fix the coord credential store at {$store->shownPath()}; the single token file does not stand in for a repo the store maps", $undetermined ? TokenFileFault::Undetermined : TokenFileFault::Misconfigured, TokenSource::Store, $store->path);
        }
        if (($refusal = $this->ownerRefusal($path, $label, $repo, $store->owner(), "the store at {$store->shownPath()}", "the store's owner", TokenSource::Store)) !== null) {
            return $refusal;
        }

        return $this->readTokenFile($path, TokenSource::Store, "{$label} (".PastedSecretShape::displayPathSetting($path).')', "the file {$label} names for {$repo}")
            ?? self::unplacedProblem($path, "the file {$label} names for {$repo}", TokenSource::Store);
    }

    /**
     * The token file must belong to the owner of the file that names it, where that file is
     * another account's to write: a problem, or null when it does (or the file is not there, which
     * the read reports). An owner this process cannot read is undetermined, never a pass.
     */
    private function ownerRefusal(string $path, string $label, string $repo, ?int $expected, string $namer, string $who, TokenSource $kind): ?TokenResolution
    {
        clearstatcache(true, $path);
        if (! file_exists($path)) {
            return null;
        }
        $identity = app(ProcessIdentity::class);
        $fileOwner = $identity->ownerOf($path);
        $shown = PastedSecretShape::displayPathSetting($path);
        if ($fileOwner === null || $expected === null) {
            return TokenResolution::problem("{$label} for {$repo} names {$shown}, and this process could not read the owner of ".($fileOwner === null ? 'that file' : $namer).', so whether it belongs to '.$who.' was NOT determined', TokenFileFault::Undetermined, $kind, $path);
        }
        if ($fileOwner !== $expected) {
            $name = fn (int $uid): string => $identity->accountName($uid) ?? "uid {$uid}";

            return TokenResolution::problem("{$label} for {$repo} names {$shown}, which is owned by {$name($fileOwner)} and not by {$who} {$name($expected)} — the bridge reads a file named there only when ".$who.' owns it', TokenFileFault::Misconfigured, $kind, $path);
        }

        return null;
    }

    /**
     * Leg 3: a resolution, a fail-loud problem, or null when it does not apply (no override set, and
     * nothing at the conventional path). Every problem carries its {@see TokenFileFault}.
     */
    private function resolveFileLeg(): ?TokenResolution
    {
        $override = $this->hasTokenPathOverride();
        try {
            $path = $this->tokenPath();
        } catch (ConfigException $e) {
            return TokenResolution::problem('no github token file: '.RedactedErrorText::of($e), TokenFileFault::Undetermined, TokenSource::TokenFile);
        }
        $shown = PastedSecretShape::displayPathSetting($path);
        $resolution = $this->readTokenFile($path, TokenSource::TokenFile, $override ? "token_path override ({$shown})" : "token file ({$shown})", 'the configured token_path');
        if ($resolution === null && $override) {
            // Authoritative but missing/blank → fail loud; nothing below stands in.
            return self::unplacedProblem($path, 'the configured token_path', TokenSource::TokenFile);
        }

        return $resolution;
    }

    /**
     * One read of a token file, for every source: the resolved token, a problem, or null when the
     * file is absent or blank (each caller decides whether that is fatal). An unfilled
     * `REPLACE_ME` is never handed out as a token.
     */
    private function readTokenFile(string $path, TokenSource $kind, string $source, string $what): ?TokenResolution
    {
        $shown = PastedSecretShape::displayPathSetting($path);
        $named = $kind === TokenSource::TokenFile ? "github token file {$shown}" : "{$what}: github token file {$shown}";
        try {
            $token = SecretFile::read($path);   // throws on insecure perms; null when absent or blank
        } catch (InsecureSecretPermsException $e) {
            return TokenResolution::problem("{$named}: ".RedactedErrorText::of($e), TokenFileFault::InsecurePermissions, $kind, $path);
        } catch (Throwable $e) {
            return TokenResolution::problem("{$named}: ".RedactedErrorText::of($e), TokenFileFault::Unreadable, $kind, $path);
        }
        if ($token === null) {
            return null;
        }
        if ($token === CoordCredentialStore::PLACEHOLDER) {
            return TokenResolution::problem("no github token at {$what}: {$shown} holds the unfilled ".CoordCredentialStore::PLACEHOLDER.' placeholder', TokenFileFault::Empty, $kind, $path);
        }

        return TokenResolution::resolved($token, $source, $kind, $path);
    }

    private static function unplacedProblem(string $path, string $what, TokenSource $kind): TokenResolution
    {
        [$fault, $clause] = self::unplaced($path);

        return TokenResolution::problem("no github token at {$what}: {$clause}", $fault, $kind, $path);
    }

    /**
     * Which of the three no-bytes states a token path is in once {@see SecretFile::read()} has
     * answered null, and how to say it. `SecretFile` folds them into one answer because no reader
     * can USE any of them; an operator fixes each differently, and a 0-byte file reported as
     * "absent" sends them looking for a file that is there (card#11201).
     *
     * @return array{0: TokenFileFault, 1: string}
     */
    private static function unplaced(string $path): array
    {
        clearstatcache(true, $path);
        $shown = PastedSecretShape::displayPathSetting($path);
        if (is_file($path)) {
            return [TokenFileFault::Empty, "{$shown} is empty"];
        }
        if (file_exists($path)) {
            return [TokenFileFault::NotAFile, "{$shown} is not a regular file"];
        }

        return [TokenFileFault::Absent, "{$shown} absent"];
    }

    private function loadWriteback(): void
    {
        if ($this->writebackLoaded) {
            return;
        }
        $this->writebackLoaded = true;
        try {
            $this->writeback = WritebackConfig::loadDefault();
        } catch (ConfigException $e) {
            $this->writebackFault = RedactedErrorText::of($e);
        }
    }

    /**
     * The single file leg 3 reads: an explicit `bridge.providers.github.token_path` override (e.g.
     * a centralized credential reused without a per-install symlink), else the conventional
     * <secret_dir>/github/token.
     *
     * @throws ConfigException when the override starts with `~` and this process has no home
     */
    public function tokenPath(): string
    {
        $override = config('bridge.providers.github.token_path');
        if (is_string($override) && trim($override) !== '') {
            return PathHelper::expandUser(trim($override), 'BRIDGE_GITHUB_TOKEN_PATH');
        }

        return TokenPath::for((string) config('bridge.secret_dir'), 'github');
    }

    /** True when an explicit token_path override is configured (authoritative within the single-file leg). */
    public function hasTokenPathOverride(): bool
    {
        $override = config('bridge.providers.github.token_path');

        return is_string($override) && trim($override) !== '';
    }

    /** Ambient GH_TOKEN, trimmed; null when unset or blank. */
    private function envToken(): ?string
    {
        $env = getenv('GH_TOKEN');
        $env = is_string($env) ? trim($env) : '';

        return $env === '' ? null : $env;
    }
}
