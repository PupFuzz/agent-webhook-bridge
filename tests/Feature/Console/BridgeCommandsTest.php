<?php

namespace Tests\Feature\Console;

use App\Bridge\Classifiers\CoordinationClassifier;
use App\Bridge\Contracts\DurableReaction;
use App\Bridge\Contracts\Handler;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Retention\RetentionGate;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\BridgePaths;
use App\Bridge\Support\ChannelSnapshotProbe;
use App\Bridge\Support\HandlerRegistry;
use App\Bridge\Support\ReceiverPhpLimits;
use App\Bridge\Tools\AuthorizedKeysRead;
use App\Bridge\Tools\CallProvenance;
use App\Bridge\Tools\SshProbeEnvironment;
use App\Bridge\Writeback\KanbanClient;
use App\Console\Commands\Bridge\InboxCommand;
use App\Console\Commands\Bridge\ReplayCommand;
use App\Models\AgentDispatch;
use App\Models\BoardToolsClientCall;
use App\Models\BoardToolsConfigSeen;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\LogIntentClassifier;
use Tests\Fixtures\ThrowingClassifier;
use Tests\Fixtures\UnreadableDeclarationClassifier;
use Tests\Support\AssertsSeatToolRemedy;
use Tests\Support\ConsoleTable;
use Tests\Support\CoordCredentialStoreFixture;
use Tests\Support\CoordRosterFixture;
use Tests\Support\PastedTokenFixture;
use Tests\Support\PreloadStub;
use Tests\TestCase;

class BridgeCommandsTest extends TestCase
{
    use AssertsSeatToolRemedy;
    use RefreshDatabase;

    private string $dir;

    private string|false $origGhToken;

    /**
     * A directory a test made unreadable, restored before {@see self::tearDown()} deletes
     * the fixture tree — `File::deleteDirectory` cannot enumerate a 0000 dir, so an
     * un-restored mode leaks the temp dir and its contents into every later run.
     */
    private ?string $unreadableDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/cli-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
        ]);
        // Hermetic: the host/CI may export GH_TOKEN, now a reconcile-token leg — clear
        // it so the reconcile-token check resolves deterministically (a test that
        // asserts no HTTP must not have GH_TOKEN silently satisfy the validity probe).
        $this->origGhToken = getenv('GH_TOKEN');
        putenv('GH_TOKEN');

        // The agents these tests configure are coord roster seats with kanban users (DL-450).
        foreach (['prod-agent' => 137, 'me' => 1, 'pm' => 100, 'impl' => crc32('impl')] as $seat => $id) {
            $this->seat($seat, $id);
        }

        // A receiver that has served a delivery under a large enough post_max_size (card#12576), so
        // the unvalidated tallies these tests pin are the legs they set up, not that one.
        ReceiverPhpLimits::observe('fpm-fcgi', '8.5', null, ['post_max_size' => '8M']);
    }

    protected function tearDown(): void
    {
        if ($this->origGhToken === false) {
            putenv('GH_TOKEN');
        } else {
            putenv('GH_TOKEN='.$this->origGhToken);
        }
        if ($this->unreadableDir !== null) {
            chmod($this->unreadableDir, 0o755);
            $this->unreadableDir = null;
        }
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @var array<string, int> roster seat => kanban user id — the one place the bridge reads it (DL-450) */
    private array $rosterSeats = [];

    /** Give $seat the kanban user $id in this install's coord roster. */
    private function seat(string $seat, int $id): void
    {
        $this->rosterSeats[$seat] = $id;
        CoordRosterFixture::configure($this->dir.'/coord', $this->rosterSeats);
    }

    private function writeAgent(): void
    {
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n");
    }

    /**
     * A usable GitHub token FILE, as an install whose runtime GitHub legs work has one. Without
     * it `github.token_file` FAILs every install that maps a repo (card#11201 / DL-453), and a
     * test asserting some OTHER leg's exit code would be measuring that instead. The stub
     * answers exactly the reads a placed file adds — {@see isGithubTokenFileRead()} — and
     * returns null for everything else, so a test's own stubs still answer what they did.
     * Call it FIRST: stubs are tried in the order registered.
     *
     * ⚑ A THIRD READ FOLLOWS WHERE AN AGENT SUBSCRIBES TO GITHUB: the webhook-subscription leg
     * lists the repo's hooks with the same file, but only where `BRIDGE_RECEIVER_BASE_URL`
     * composes a receiver URL — so it is reached on a runner whose `.env` sets one and not on a
     * box without one. It is answered `403` (a token that may not list hooks), which that leg
     * reports as COULD NOT LOOK and never as a fail, so these tests stay about their own leg.
     */
    private function placeUsableGithubTokenFile(): void
    {
        File::ensureDirectoryExists($this->dir.'/github');
        File::put($this->dir.'/github/token', 'ghp_usable');
        chmod($this->dir.'/github/token', 0o600);
        Http::fake(function (Request $request) {
            if (preg_match('#^https://api\.github\.com/repos/[^/]+/[^/]+/hooks\?#', $request->url()) === 1) {
                return Http::response(['message' => 'Must have admin rights to Repository.'], 403);
            }
            if (! self::isGithubTokenFileRead($request->url())) {
                return null;
            }

            return match (true) {
                str_ends_with($request->url(), '/rate_limit') => Http::response([], 200, ['X-OAuth-Scopes' => 'repo']),
                $request->url() === 'https://api.github.com/user' => Http::response(['login' => 'token-bot']),
                // github.repo_access's write probe: a comment with body {} — a token that can write gets 422.
                $request->method() === 'POST' => Http::response(['message' => 'Validation Failed'], 422),
                str_contains($request->url(), '/issues/comments') => Http::response([]),
                str_contains($request->url(), '/pulls?') => Http::response([['number' => 7, 'locked' => false]]),
                default => Http::response(['full_name' => 'owner/repo', 'default_branch' => 'main', 'private' => true]),
            };
        });
    }

    /**
     * The token-file leg's scope read, github.token_sources' `GET /user`, the reconcile probe of one mapped repo, or one of
     * github.repo_access's probes of it (the dedupe read, the pull-request read, the pull-request pick and the comment probe).
     */
    private static function isGithubTokenFileRead(string $url): bool
    {
        return $url === 'https://api.github.com/rate_limit'
            || $url === 'https://api.github.com/user'
            || preg_match('#^https://api\.github\.com/repos/[^/]+/[^/]+(/issues/comments\?per_page=1|/pulls\?per_page=1&state=all|/pulls\?state=all&per_page=30|/issues/7/comments)?$#', $url) === 1;
    }

    /**
     * For a test whose subject is that the BOARD is never asked: with a usable token file placed,
     * the only requests are the GitHub reads it adds, and anything else is the defect.
     */
    private function assertOnlyTheGithubTokenFileReadsWereSent(): void
    {
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/rate_limit');
        Http::assertNotSent(fn (Request $request): bool => ! self::isGithubTokenFileRead($request->url()));
    }

    /**
     * The board stage order `WritebackBoardStateCheck` reads for EVERY mapping, from
     * `/boards/{board}/preload.json`.
     *
     * ⚑ Leaving it unstubbed does NOT just make that one leg quieter. The whole
     * per-mapping block sits inside one `catch (Throwable)`, so the unstubbed read
     * replaces every later line the block would have produced with a single
     * `could not read board … with the writeback token` — and a test asserting on one of
     * those later lines then passes over a block that never ran (card#7300). Before
     * `Http::preventStrayRequests()` the read also LEFT THE PROCESS, so the verdict was a
     * function of whether the runner could resolve the fixture host.
     *
     * The stage set is what the cases routed through here need present for the
     * stage-existence leg to run its HEALTHY arm; the body shape and the bound on reading it
     * as a real board belong to {@see PreloadStub}. A case that needs an id to be MISSING from
     * the board stubs its own preload, which the `$stubs + $this->fakePreload()` order keeps
     * ahead of this one (CLAUDE_GOTCHAS.md G-020).
     *
     * ⚑ `swimlanes` is present and EMPTY, which is not the same as absent: absent is what
     * `WritebackBoardStateCheck` reports as "carried no swimlane collection at all".
     *
     * @return array<string, mixed>
     */
    private function fakePreload(int $boardId = 8): array
    {
        return PreloadStub::stub($boardId, [21 => 1, 49 => 2, 50 => 3, 52 => 4, 53 => 5], swimlanes: []);
    }

    private function event(): WebhookEvent
    {
        return WebhookEvent::create([
            'delivery_id' => 'evt-1', 'provider' => 'kanban', 'scope_id' => '5',
            'event_type' => 'task.created', 'actor_id' => '999',
            'payload' => ['subject_id' => 42, 'board_id' => 5, 'payload' => ['name' => 'Ship it']],
        ]);
    }

    public function test_check_passes_with_valid_config(): void
    {
        $this->writeAgent();
        $this->artisan('bridge:check')->assertExitCode(0);
    }

    public function test_check_fails_without_secret_dir(): void
    {
        config(['bridge.secret_dir' => null]);
        $this->artisan('bridge:check')->assertExitCode(1);
    }

    public function test_check_names_an_unreadable_config_dir_as_why_the_agent_plane_did_not_run(): void
    {
        // DL-248: a config dir that EXISTS but the bridge user cannot read passes
        // `is_dir()` and globs empty, so the arm BELOW this one would tell the operator
        // the install has no agent config files — a confidently false claim about an
        // install that holds one. The state is CONSTRUCTED rather than reasoned about,
        // and the three facts the arm rests on are asserted before the command runs:
        // otherwise a change to any of them would leave this test green against a
        // different code path.
        $configDir = $this->dir.'/unreadable-config';
        File::ensureDirectoryExists($configDir);
        File::put($configDir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n");
        config(['bridge.config_dir' => $configDir]);
        // Recorded BEFORE the chmod: tearDown must restore the mode even if the chmod is
        // the last thing that succeeds, or File::deleteDirectory leaves it behind and
        // every later test in this process inherits an undeletable temp dir.
        $this->unreadableDir = $configDir;
        chmod($configDir, 0o000);
        clearstatcache(true, $configDir);

        // GUARD THE PRECONDITION, NEVER ASSUME IT. A root runner reads a 0000 directory,
        // which would silently invert this test into a decoration for the arm below.
        if (is_readable($configDir)) {
            $this->markTestSkipped('this runner can read a 0000 directory (running as root?), so the unreadable-config-dir arm is unreachable here');
        }
        $this->assertTrue(is_dir($configDir), 'an unreadable dir still passes is_dir() — that is the whole trap');
        // Asserted as the SCAN sees it, not as `glob()` spells it: an unreadable dir makes
        // glob() return `[]` on some platforms and `false` on others, and `handle()`
        // coalesces both to an empty iteration. Pinning one of the two spellings would be
        // asserting something this arm does not depend on.
        $this->assertSame([], glob($configDir.'/*.yml') ?: [], 'the YAML scan must find nothing, which is what makes the arm below reachable');

        $this->artisan('bridge:check')
            ->expectsOutputToContain('the config dir could not be listed (it needs read + execute for this account), so no agent config was loaded')
            ->doesntExpectOutputToContain('this install has no agent config files')
            ->assertExitCode(0);
    }

    /**
     * ⭐ THE MODE THE OLD PREDICATE GOT WRONG (card#8973 / DL-360). A directory at 0400 is
     * `is_readable()` and is NOT traversable, so `glob()` comes back empty and the arm above
     * — which asked `is_readable` — did not fire on it: the operator was told the install
     * holds no agent config files, over an install holding one. LISTING a directory needs the
     * search (execute) bit, and the scan now publishes what it actually managed
     * (`CheckContext::$configDirScanned`) instead of every reader re-deriving a different
     * approximation of it.
     *
     * ⚑ TWO CONSUMERS ARE ASSERTED, because one of them is the reason the field exists: the
     * skip reason above, and the LOST leg's gate — which must withhold its verdict rather
     * than report a recorded seat's block missing off a directory it could not read.
     */
    public function test_check_treats_a_readable_but_untraversable_config_dir_as_unscanned(): void
    {
        $this->skipAsRoot();
        $configDir = $this->dir.'/mode-0400-config';
        File::ensureDirectoryExists($configDir);
        File::put($configDir.'/prod-agent.yml', "subscriptions: []\n");
        config(['bridge.config_dir' => $configDir]);
        BoardToolsConfigSeen::query()->create([
            'agent' => 'prod-agent', 'transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4,
            'first_seen_at' => now()->subDay(), 'last_seen_at' => now()->subHour(),
        ]);
        $this->unreadableDir = $configDir;
        chmod($configDir, 0o400);
        clearstatcache(true, $configDir);

        // GUARD THE PRECONDITION, NEVER ASSUME IT — and the guard is the whole trap: the dir
        // reports READABLE and still globs empty. A runner where either half is false would
        // leave this test green against a different code path.
        $this->assertTrue(is_readable($configDir), 'a 0400 dir is readable — that IS the trap the old predicate fell into');
        $this->assertFalse(is_executable($configDir), 'this runner can traverse a 0400 directory, so the state under test is unreachable here');
        $this->assertSame([], glob($configDir.'/*.yml') ?: [], 'the YAML scan must find nothing, or this test is not about an unscanned dir');

        $this->artisan('bridge:check')
            ->expectsOutputToContain('the config dir could not be listed (it needs read + execute for this account), so no agent config was loaded')
            ->doesntExpectOutputToContain('this install has no agent config files')
            ->expectsOutputToContain('the config dir could not be scanned this run, so 1 recorded seat(s) cannot be checked for a LOST block')
            ->doesntExpectOutputToContain('block LOST')
            ->assertExitCode(0);

        // THE CONTROL, and it is what makes the four assertions above non-vacuous: the same
        // fixture with the search bit restored takes the opposite branch on every one of
        // them — and the recorded seat, whose YAML carries no board_tools block, is now
        // genuinely LOST.
        chmod($configDir, 0o755);
        clearstatcache(true, $configDir);

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('the config dir could not be listed (it needs read + execute for this account), so no agent config was loaded')
            ->doesntExpectOutputToContain('cannot be checked for a LOST block')
            ->expectsOutputToContain('board_tools: agent prod-agent: block LOST')
            ->assertExitCode(1);
    }

    public function test_check_names_an_empty_config_dir_as_why_the_agent_plane_did_not_run(): void
    {
        // DL-248, and the SIBLING of the arm above rather than a second copy of it: the
        // per-agent skip reason is a five-arm `match(true)` whose third and fourth arms are
        // BOTH true on a config dir that exists, is readable, and holds no `*.yml` —
        // `$agentNames === []` and `$configs === []` are the same empty state there. Arm 3
        // wins by POSITION alone, so nothing but this test stops a delete or a reorder, and
        // the shape it protects is a FRESH INSTALL before its first agent YAML is written —
        // `bridge:check`'s primary first-run audience. Without arm 3 that operator is told
        // "no agent config parsed (see the errors above)" on an exit-0 run with no errors
        // above it, which is the same confidently-false-diagnosis class as the unreadable
        // arm, one position down.
        $configDir = $this->dir.'/empty-config';
        File::ensureDirectoryExists($configDir);
        config(['bridge.config_dir' => $configDir]);

        // The state is CONSTRUCTED and its three facts pinned before the command runs —
        // this arm is reachable only while all three hold, and a change to any of them
        // would otherwise leave this test green against a different arm.
        $this->assertTrue(is_dir($configDir));
        $this->assertTrue(is_readable($configDir), 'a readable dir is what separates this arm from the one above it');
        $this->assertSame([], glob($configDir.'/*.yml') ?: [], 'the YAML scan must find nothing — that is the state both arms answer for');

        $this->artisan('bridge:check')
            ->expectsOutputToContain('this install has no agent config files (no *.yml in the config dir)')
            ->doesntExpectOutputToContain('no agent config parsed')
            ->assertExitCode(0);
    }

    public function test_check_fails_on_configured_provider_without_adapter(): void
    {
        // B-15: a config('bridge.providers') key with no WebhookAdapterFactory
        // adapter is dead config (the receiver would 400 unknown_provider).
        $this->writeAgent();
        config(['bridge.providers.gitlab' => ['api_base_url' => 'https://gitlab.example.com/api/v4']]);
        $this->artisan('bridge:check')
            ->expectsOutputToContain('no adapter')
            ->assertExitCode(1);
    }

    public function test_check_warns_on_missing_writeback_token(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        // The board-visibility probe (DL-026) is reachable here; with no token the
        // factory throws before any HTTP, but fake to harden against a real call.
        Http::fake();
        $this->artisan('bridge:check')
            ->expectsOutputToContain('writeback token')
            ->assertExitCode(0);   // warn, not fail
        $this->assertOnlyTheGithubTokenFileReadsWereSent();
    }

    private function writeSshAgent(): void
    {
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb');   // gitleaks:allow — test fixture
        File::put($this->dir.'/me.yml', "subscriptions: []\n"
            ."board_tools:\n  transport: ssh\n  board_id: 10\n  swimlane_id: 4\n  create_stage_id: 55\n");
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
    }

    private function bindSshEnv(string $authorizedKeys, bool $isRoot = false, bool $fips = false, ?string $sshdConfig = null): void
    {
        $this->app->instance(SshProbeEnvironment::class, new class($authorizedKeys, $isRoot, $fips, $sshdConfig) implements SshProbeEnvironment
        {
            public function __construct(private string $keys, private bool $root, private bool $fips, private ?string $sshd) {}

            public function isRoot(): bool
            {
                return $this->root;
            }

            public function fipsEnabled(): bool
            {
                return $this->fips;
            }

            public function runUser(): string
            {
                return 'bridge';
            }

            public function runUserHome(): string
            {
                return '/home/bridge';
            }

            public function homeForUser(string $user): ?string
            {
                return "/home/{$user}";
            }

            // bridge:check never renders the setup packet, so the packet's uid compare has
            // no reader on this fake — both legs answer UNMEASURED, which is the safe arm.
            public function uidForUser(string $user): ?int
            {
                return null;
            }

            public function euid(): ?int
            {
                return null;
            }

            public function sshdEffectiveConfig(?string $forUser = null): ?string
            {
                return $this->root ? $this->sshd : null;
            }

            public function readAuthorizedKeys(string $path): AuthorizedKeysRead
            {
                // '' models a file this run could not READ (the unverifiable setup these
                // cases assert), never an absent one — see AuthorizedKeysRead.
                return $this->keys === ''
                    ? AuthorizedKeysRead::unreadable()
                    : AuthorizedKeysRead::text($this->keys);
            }

            // These cases state ONE authorized_keys file, so no two paths name one file
            // and a path is its own identity. The aliased shape is covered where it can
            // be measured rather than stated: SystemSshProbeEnvironmentTest.
            public function fileIdentity(string $path): string
            {
                return $path;
            }

            public function sshRoundTrip(string $target, string $stdin): array
            {
                return ['exit' => 1, 'stdout' => '', 'stderr' => 'not used'];
            }
        });
    }

    public function test_check_fails_when_ssh_pinned_line_grants_pty(): void
    {
        // A present-but-bad forced-command line (restrict,pty) flips bridge:check to
        // FAILURE via the offline SSH-transport probe.
        Http::fake();
        $this->writeSshAgent();
        $this->bindSshEnv('command="php artisan bridge:tools-call --agent=me",restrict,pty ssh-ed25519 AAAA me');
        $this->artisan('bridge:check')
            ->expectsOutputToContain('still grants')
            ->assertExitCode(1);
    }

    public function test_check_runs_the_ssh_legs_when_the_board_tools_client_is_unavailable(): void
    {
        // DL-275 (card#5474) NARROWED this envelope's skip set rather than removing it. The
        // client-unavailable arm still warns and still skips the per-agent board-STATE legs
        // (they read the client), but the ssh legs now RUN: the pinned-line probe is offline
        // and the advisory reads a map the ssh loop itself fills, so neither reads the client
        // that failed to construct.
        //
        // This test was previously the witness for the opposite behavior. It is rewritten, not
        // deleted, because the half it protects is still real — `Http::assertNothingSent()` is
        // what proves the board-STATE legs did not run, and it is the assertion that reds if a
        // later change lets them through on a null client.
        Http::fake();
        $this->writeSshAgent();
        File::delete($this->dir.'/kanban/writeback-token');   // → the factory throws
        $this->bindSshEnv('command="php artisan bridge:tools-call --agent=me",restrict ssh-ed25519 AAAA me');

        $this->artisan('bridge:check')
            ->expectsOutputToContain('fix: correct what the detail names: BRIDGE_KANBAN_API_BASE_URL in .env, or the token file, which a person, never an agent, places with mode 600, owned by the user the receiver runs as; after a change to .env, run `php artisan config:cache` again if the config is cached, and re-run bridge:check')
            ->expectsOutputToContain('board_tools ssh:')
            ->assertExitCode(0);   // a GOOD pinned line: the ssh legs ran and found nothing wrong
        Http::assertNothingSent();
    }

    public function test_check_fails_on_a_bad_ssh_pinned_line_even_with_no_writeback_token(): void
    {
        // THE DEFECT card#5474 NAMED, AS A REGRESSION LEG (DL-275). Before the fix this exact
        // install exited 0 in silence: the same `pty`-granting forced-command line that
        // `test_check_fails_when_ssh_pinned_line_grants_pty` proves exits 1 was reduced to
        // nothing at all by deleting an unrelated secret the ssh check never reads.
        //
        // That sibling test is this one's CONTROL — the two differ in exactly one variable
        // (the writeback token), so a revert of the DL-275 guard change reds this leg while
        // leaving the control green, which is what makes the pair discriminating rather than
        // merely green.
        Http::fake();
        $this->writeSshAgent();
        File::delete($this->dir.'/kanban/writeback-token');   // → the factory throws
        $this->bindSshEnv('command="php artisan bridge:tools-call --agent=me",restrict,pty ssh-ed25519 AAAA me');

        $this->artisan('bridge:check')
            ->expectsOutputToContain('the kanban writeback client is unavailable')
            ->expectsOutputToContain('still grants')
            ->assertExitCode(1);
        Http::assertNothingSent();
    }

    public function test_check_passes_with_good_ssh_line_unprivileged(): void
    {
        // A good pinned line + a non-root run stays exit 0. The account sshd posture is no
        // longer probed (card 5091 retired it), so there is no UNVERIFIED posture warn.
        Http::fake();
        $this->writeSshAgent();
        $this->bindSshEnv('command="php artisan bridge:tools-call --agent=me",restrict ssh-ed25519 AAAA me');
        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('PasswordAuthentication')
            ->assertExitCode(0);
    }

    public function test_check_ignores_account_password_auth_posture(): void
    {
        // Card 5091 (red-when-reverted): the ssh-account routinely doubles as the operator's
        // interactive login, so bridge:check must NOT flip red on its PasswordAuthentication /
        // idle posture — the pinned forced-command key is the sole boundary. As root with a good
        // pinned line at the authoritative path, PasswordAuthentication yes is now IGNORED (was a
        // hard FAIL). Reintroducing the posture leg turns this exit-0 assertion red.
        Http::fake();
        $this->writeSshAgent();
        $this->bindSshEnv(
            'command="php artisan bridge:tools-call --agent=me",restrict ssh-ed25519 AAAA me',
            isRoot: true,
            sshdConfig: "authorizedkeysfile .ssh/authorized_keys\npasswordauthentication yes\n",
        );
        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('PasswordAuthentication')
            ->assertExitCode(0);
    }

    /** An agent that landed on ssh via the DL-225 default (no explicit transport: key). */
    private function writeImplicitDefaultSshAgent(): void
    {
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb');   // gitleaks:allow — test fixture
        File::put($this->dir.'/me.yml', "subscriptions: []\n"
            ."board_tools:\n  board_id: 10\n  swimlane_id: 4\n  create_stage_id: 55\n");   // NO transport: key
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
    }

    public function test_check_advises_when_agent_is_on_ssh_by_the_v0680_default_without_setup(): void
    {
        // DL-225 pre-upgrade advisory: an agent with no explicit transport: key now reads
        // as ssh, and with no completed ssh setup its loopback path breaks on upgrade.
        // Empty authorized_keys + non-root ⇒ incomplete ⇒ the advisory FIRES (warn, exit 0).
        Http::fake();
        $this->writeImplicitDefaultSshAgent();
        $this->bindSshEnv('');   // no pinned line, unprivileged → setup incomplete
        $this->artisan('bridge:check')
            ->expectsOutputToContain('on ssh by the v0.68.0 default')
            ->assertExitCode(0);
    }

    public function test_check_does_not_advise_when_transport_is_explicit(): void
    {
        // Negative control: an EXPLICIT transport: ssh choice is intentional — the
        // advisory must NOT fire even though this setup is equally incomplete.
        Http::fake();
        $this->writeSshAgent();   // explicit transport: ssh
        $this->bindSshEnv('');    // equally incomplete setup
        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('on ssh by the v0.68.0 default')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_ci_failure_workflow_patterns_is_set(): void
    {
        // DL-197: the failure-name filter inverts the family's fail-loud posture — a
        // stale/typo'd pattern silently blackholes every CI-failure wake — so
        // bridge:check surfaces the configured patterns at preflight (warn, never fail).
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."classifier:\n  class: App\\Bridge\\Classifiers\\CoordinationClassifier\n"
            ."  config:\n    families: [impl-ci-wake]\n    ci_failure_workflow_patterns: [protocol integrity]\n");
        $this->artisan('bridge:check')
            ->expectsOutputToContain('ci_failure_workflow_patterns')
            ->assertExitCode(0);   // warn, not fail
    }

    public function test_check_fails_on_malformed_ci_failure_workflow_patterns(): void
    {
        // A non-list value throws at parse (the classify path would 5xx on it) — the
        // check surfaces it per-agent and fails, instead of crashing the whole run.
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."classifier:\n  class: App\\Bridge\\Classifiers\\CoordinationClassifier\n"
            ."  config:\n    families: [impl-ci-wake]\n    ci_failure_workflow_patterns: not-a-list\n");
        $this->artisan('bridge:check')
            ->expectsOutputToContain('ci_failure_workflow_patterns')
            ->assertExitCode(1);
    }

    public function test_check_warns_when_explicit_wake_membership_omits_comment_to(): void
    {
        // DL-213: comment_to is a fleet default, but an install that set wake_membership
        // explicitly overrides it — bridge:check surfaces that its directed-reply wakes
        // are dark (warn, never fail). coord-message family is on (unset families default).
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."classifier:\n  class: App\\Bridge\\Classifiers\\CoordinationClassifier\n"
            ."  config:\n    wake_membership: [to_me, to_all]\n");
        $this->artisan('bridge:check')
            ->expectsOutputToContain('omits comment_to')
            ->assertExitCode(0);   // warn, not fail
    }

    public function test_check_does_not_warn_when_wake_membership_is_absent(): void
    {
        // The absent-key install inherits the default (now WITH comment_to) — no gap, no warn.
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."classifier:\n  class: App\\Bridge\\Classifiers\\CoordinationClassifier\n");
        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('omits comment_to')
            ->assertExitCode(0);
    }

    public function test_check_does_not_warn_when_wake_membership_includes_comment_to(): void
    {
        // Explicit list that already carries comment_to → no gap, no warn.
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."classifier:\n  class: App\\Bridge\\Classifiers\\CoordinationClassifier\n"
            ."  config:\n    wake_membership: [to_me, to_all, comment_to]\n");
        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('omits comment_to')
            ->assertExitCode(0);
    }

    public function test_check_fails_on_malformed_wake_membership(): void
    {
        // A non-list value throws at parse (the classify path would 5xx on it) — the check
        // surfaces it per-agent and fails, instead of crashing the whole run.
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."classifier:\n  class: App\\Bridge\\Classifiers\\CoordinationClassifier\n"
            ."  config:\n    wake_membership: not-a-list\n");
        $this->artisan('bridge:check')
            ->expectsOutputToContain('wake_membership')
            ->assertExitCode(1);
    }

    public function test_check_reports_retention_on_when_enabled_and_usable(): void
    {
        // The posture line is the anti-DL-012 signal; pin that a healthy config
        // actually emits it (and does NOT emit the failure line when nothing failed).
        $this->writeAgent();
        config(['bridge.retention.enabled' => true, 'bridge.retention.older_than' => '30d']);
        Cache::forget(RetentionGate::ERROR_KEY);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('retention: on')
            ->doesntExpectOutputToContain('LAST PASS FAILED')
            ->assertExitCode(0);
    }

    public function test_check_surfaces_a_persistent_retention_failure_from_the_marker(): void
    {
        // Finding from the DL-199 review: config being valid does NOT mean retention
        // is RUNNING — a pass that throws backs off a full interval and drains nothing
        // while the posture line reads healthy. The gate records its last throw; the
        // preflight must surface it (warn, never fail — an install-check must not fail
        // on a runtime condition it can only report).
        $this->writeAgent();
        config(['bridge.retention.enabled' => true, 'bridge.retention.older_than' => '30d']);
        Cache::put(RetentionGate::ERROR_KEY, [
            'at' => '2026-07-18T00:00:00+00:00',
            'exception' => 'RuntimeException',
            'error' => 'bridge: failed to lock inbox.jsonl for rewrite',
        ], 3600);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('LAST PASS FAILED')
            ->assertExitCode(0);
    }

    public function test_check_fails_on_malformed_writeback_json(): void
    {
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', 'not json {');
        $this->artisan('bridge:check')
            ->expectsOutputToContain('writeback.json')
            ->assertExitCode(1);
    }

    public function test_check_fails_on_a_refused_write_token_path_naming_its_repo_and_still_checks_the_rest(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => [
                'owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]],
                'owner/bad' => ['board_id' => 8, 'stages' => ['merged' => 52], 'write_token_path' => '~other/github-write-token'],
            ],
        ]));

        $this->artisan('bridge:check')
            ->expectsOutputToContain('writeback.json: 2 repo mapping(s)')
            ->expectsOutputToContain('mapping for owner/bad write_token_path must be an absolute path or start with ~/ (not ~user/), naming a token file')
            ->expectsOutputToContain("fix: set the repo's write_token_path in writeback.json")
            ->assertExitCode(1);
    }

    public function test_check_warns_on_malformed_alert_channel(): void
    {
        $this->placeUsableGithubTokenFile();
        // FR-4: alert_channel with both socket+url is malformed → warn, never fail
        // (an opt-in diagnostic must not fail the install check).
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'alert_channel' => ['socket' => '/run/a.sock', 'url' => 'http://127.0.0.1:9931/'],
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        Http::fake();
        $this->artisan('bridge:check')
            ->expectsOutputToContain('fix: specify exactly one of socket or url')
            ->assertExitCode(0);   // warn, not fail
    }

    public function test_check_warns_on_non_localhost_alert_channel_url(): void
    {
        $this->placeUsableGithubTokenFile();
        // FR-4: a non-loopback alert url is rejected (warn).
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'alert_channel' => ['url' => 'http://example.com/'],
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        Http::fake();
        $this->artisan('bridge:check')
            ->expectsOutputToContain('alert_channel: url must point at')
            ->assertExitCode(0);
    }

    public function test_check_warns_on_alert_channel_url_with_userinfo(): void
    {
        $this->placeUsableGithubTokenFile();
        // card#4495: the check must not green-light a userinfo URL that the
        // runtime sender (LocalhostUrl::assertValid) rejects at send time —
        // http://user:pass@127.0.0.1/ passes the scheme+host checks but is a
        // credential-leaking SSRF shape the sender refuses.
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'alert_channel' => ['url' => 'http://user:pass@127.0.0.1:9931/hook'],
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        Http::fake();
        $this->artisan('bridge:check')
            ->expectsOutputToContain('must not contain a userinfo component')
            ->assertExitCode(0);
    }

    private function writeWritebackWithToken(bool $sharedBoard = false): void
    {
        $this->writeAgent();
        $mappings = ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]];
        if ($sharedBoard) {
            $mappings['owner/other'] = ['board_id' => 8, 'stages' => ['merged' => 52]];
        }
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => $mappings,
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            // These visibility/swimlane/orphan checks fake the scan path; pin scan
            // (default is now `ref`, DL-031). The ref by-ref reachability probe has
            // its own dedicated tests.
            'bridge.writeback.correlation' => 'scan',
        ]);
    }

    public function test_one_check_run_never_sends_github_the_same_request_twice(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeWritebackWithToken();
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => []])] + $this->fakePreload());

        $this->assertSame(0, Artisan::call('bridge:check'));

        $requests = Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.github.com/'))
            ->map(fn (array $sent): string => $sent[0]->method().' '.$sent[0]->url())->countBy()->all();
        $this->assertSame([
            'GET https://api.github.com/repos/owner/repo' => 1,
            'GET https://api.github.com/rate_limit' => 1,
            'GET https://api.github.com/repos/owner/repo/issues/comments?per_page=1' => 1,
            'GET https://api.github.com/repos/owner/repo/pulls?per_page=1&state=all' => 1,
            'GET https://api.github.com/repos/owner/repo/pulls?state=all&per_page=30' => 1,
            'POST https://api.github.com/repos/owner/repo/issues/7/comments' => 1,
            'GET https://api.github.com/user' => 1,
        ], $requests);
    }

    public function test_check_warns_when_the_resolved_reconcile_token_is_invalid(): void
    {
        // DL-186: a resolved-but-expired reconcile token (classically a stale
        // <secret_dir>/github/token shadowing the store map) passes resolvability
        // but 401s every repo at reconcile time. bridge:check probes VALIDITY and
        // warns (never fails), naming the resolved leg so the shadow surfaces at
        // preflight rather than on the first reconcile run.
        $this->writeWritebackWithToken();
        File::ensureDirectoryExists($this->dir.'/github');
        File::put($this->dir.'/github/token', 'stale-token');
        chmod($this->dir.'/github/token', 0o600);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => []]),
            'https://api.github.com/*' => Http::response(['message' => 'Bad credentials'], 401),
        ] + $this->fakePreload());

        // The reconcile leg still WARNS (DL-186) — asserted on its severity-marked line, so a
        // reconcile line that turned FAIL would red here. The run now exits 1 because the same
        // stale file is the token the receiver's GitHub legs use, and `github.token_file` FAILs a
        // token GitHub answers 401 (card#11201 / DL-453).
        $this->assertSame(1, Artisan::call('bridge:check'));
        $out = Artisan::output();
        $this->assertMatchesRegularExpression('/^WARN: reconcile: owner\/repo: token from token file \(/m', $out);
        $this->assertMatchesRegularExpression('/^FAIL: github token file: GitHub REFUSES the token in token file/m', $out);
    }

    /** @return array<string, array{0: callable(CoordCredentialStoreFixture, string): void, 1: string}> */
    public static function pastedTokenStores(): array
    {
        return [
            'as the map value' => [fn ($s, $t) => $s->write(['github.com/owner/repo' => $t], []), '/^FAIL: github token file: .*credential-shaped/m'],
            'as a map name' => [fn ($s, $t) => $s->raw("[git-credential-map]\n{$t} = two words\n"), '/^FAIL: github token file: .*line 2 maps a \[git-credential-map\] name/m'],
            'as BRIDGE_COORD_CREDENTIALS_PATH' => [fn ($s, $t) => config(['bridge.coord_credentials_path' => $t]), "/^FAIL: github token file: BRIDGE_COORD_CREDENTIALS_PATH is '<a credential-shaped value, sha256:/m"],
            'as BRIDGE_GITHUB_TOKEN_PATH' => [function ($s, $t): void {
                $s->write([], []);
                config(['bridge.providers.github.token_path' => $t]);
            }, '/^FAIL: github token file: .*<a credential-shaped value, sha256:[0-9a-f]{8}> absent/m'],
        ];
    }

    /** @param  callable(CoordCredentialStoreFixture, string): void  $arrange */
    #[DataProvider('pastedTokenStores')]
    public function test_check_never_prints_a_token_pasted_into_the_coord_credential_store(callable $arrange, string $witness): void
    {
        $pasted = PastedTokenFixture::value();
        $this->writeWritebackWithToken();
        $arrange((new CoordCredentialStoreFixture($this->dir.'/coord'))->use(), $pasted);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => []]),
            'https://api.github.com/*' => Http::response([], 200),
        ] + $this->fakePreload());

        $this->assertSame(1, Artisan::call('bridge:check'));
        $out = Artisan::output();

        $this->assertStringNotContainsString($pasted, $out);
        $this->assertMatchesRegularExpression($witness, $out);
        $this->assertSame(1, Artisan::call('bridge:check', ['--format' => 'json']));
        $this->assertStringNotContainsString($pasted, Artisan::output());
    }

    /**
     * An install whose roster sits in its own directory with `BRIDGE_COORD_CREDENTIALS_PATH` unset —
     * the pm shape, where the framework keeps the store elsewhere (card#11619). Returns the path the
     * bridge guesses for the store, which nothing has written.
     */
    private function rosterWithoutCredentialsSetting(): string
    {
        $coord = $this->dir.'/coord-repo';
        File::ensureDirectoryExists($coord);
        File::copy(base_path('tests/Fixtures/coord-roster-empty.json'), $coord.'/coordination.config.json');
        config(['bridge.coord_config_path' => $coord.'/coordination.config.json', 'bridge.coord_credentials_path' => null]);
        $this->writeWritebackWithToken();
        $this->placeUsableGithubTokenFile();
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => []])] + $this->fakePreload());

        return $coord.'/credentials.ini';
    }

    public function test_check_warns_when_the_defaulted_coord_credential_store_is_absent(): void
    {
        $guessed = $this->rosterWithoutCredentialsSetting();

        Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertMatchesRegularExpression('/^WARN: github token file: BRIDGE_COORD_CREDENTIALS_PATH is unset and there is no coord credential store at '.preg_quote($guessed, '/').', so every repo/m', $out);
        $this->assertStringContainsString('  fix: set BRIDGE_COORD_CREDENTIALS_PATH in .env', $out);
        $this->assertStringNotContainsString('ghp_usable', $out);
        Artisan::call('bridge:check', ['--format' => 'json']);
        $json = Artisan::output();
        $this->assertStringContainsString('BRIDGE_COORD_CREDENTIALS_PATH is unset', $json);
        $this->assertStringNotContainsString('ghp_usable', $json);
    }

    /** @return array<string, array{0: callable(self, string): void}> */
    public static function credentialStoreNotMissingAtDefault(): array
    {
        return [
            'the setting names an absent store' => [fn (self $t, string $guessed) => config(['bridge.coord_credentials_path' => $t->dir.'/elsewhere/credentials.ini'])],
            'a store exists at the default' => [fn (self $t, string $guessed) => (new CoordCredentialStoreFixture(dirname($guessed)))->write([], [])],
            // The unset roster has its own message (CoordCredentialStore::faultClause()).
            'the roster is unset' => [fn (self $t, string $guessed) => config(['bridge.coord_config_path' => null])],
        ];
    }

    /** @param  callable(self, string): void  $arrange */
    #[DataProvider('credentialStoreNotMissingAtDefault')]
    public function test_check_does_not_warn_about_the_defaulted_store_when(callable $arrange): void
    {
        $arrange($this, $this->rosterWithoutCredentialsSetting());

        Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertStringContainsString('github token file', $out, 'the leg ran');
        $this->assertStringNotContainsString('BRIDGE_COORD_CREDENTIALS_PATH is unset', $out);
        $this->assertStringNotContainsString('ghp_usable', $out);
    }

    /** @return array<string, array{0: callable(self, string): void, 1: string}> */
    public static function pastedTokenPathSettings(): array
    {
        return [
            'as BRIDGE_COORD_CONFIG_PATH' => [function (self $t, string $pasted): void {
                $t->writeAgent();
                config(['bridge.coord_config_path' => $pasted]);
            }, "/^FAIL: agent roster: BRIDGE_COORD_CONFIG_PATH is '<a credential-shaped value, sha256:[0-9a-f]{8}>'/m"],
            'as an agent YAML api token_path' => [function (self $t, string $pasted): void {
                File::put($t->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\napi:\n  kanban:\n    token_path: {$pasted}\n");
            }, '/^WARN: agent prod-agent: kanban API token not readable at <a credential-shaped value, sha256:[0-9a-f]{8}> /m'],
            'as a board_tools.auth.token_path' => [function (self $t, string $pasted): void {
                $t->writeToolsAgentYaml('impl', $pasted);
            }, '/board_tools: agent impl: no token at <a credential-shaped value, sha256:[0-9a-f]{8}> /m'],
        ];
    }

    /**
     * card#11261 — a token pasted where a path setting belongs is in neither `bridge:check`'s text
     * nor its JSON, and the finding naming the setting is still there (the witness).
     *
     * @param  callable(self, string): void  $arrange
     */
    #[DataProvider('pastedTokenPathSettings')]
    public function test_check_prints_a_fingerprint_for_a_token_pasted_into_these_path_settings(callable $arrange, string $witness): void
    {
        $pasted = PastedTokenFixture::value();
        $arrange($this, $pasted);
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => []])] + $this->fakePreload());

        Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertStringNotContainsString($pasted, $out);
        $this->assertMatchesRegularExpression($witness, $out);
        Artisan::call('bridge:check', ['--format' => 'json']);
        $json = Artisan::output();
        $this->assertStringNotContainsString($pasted, $json);
        $this->assertStringContainsString('credential-shaped value', $json);
    }

    public function test_check_classifies_the_reconcile_token_probe_status_into_a_hint(): void
    {
        // The shared GitHubRepoProbe gives bridge:check the status classification it
        // previously lacked: a 401 reads "expired/revoked" and a 403/404 "needs `repo`
        // scope" (matching bridge:reconcile), not a bare "HTTP {status}". One substring
        // per case — Laravel's expectsOutputToContain sets one Mockery expectation per
        // call, so two substrings from the SAME warn line collide.
        $this->writeWritebackWithToken();
        File::ensureDirectoryExists($this->dir.'/github');
        File::put($this->dir.'/github/token', 'stale-token');
        chmod($this->dir.'/github/token', 0o600);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => []]),
            'https://api.github.com/*' => Http::response(['message' => 'Bad credentials'], 401),
        ] + $this->fakePreload());

        // Exit 1 from `github.token_file`, not from this leg: see the test above (card#11201).
        $this->assertSame(1, Artisan::call('bridge:check'));
        $this->assertMatchesRegularExpression('/^WARN: reconcile: owner\/repo: token from .* HTTP 401 \(token expired\/revoked\)/m', Artisan::output());
    }

    public function test_check_classifies_a_403_probe_as_a_scope_hint(): void
    {
        $this->writeWritebackWithToken();
        File::ensureDirectoryExists($this->dir.'/github');
        File::put($this->dir.'/github/token', 'scopeless-token');
        chmod($this->dir.'/github/token', 0o600);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => []]),
            'https://api.github.com/*' => Http::response(['message' => 'Forbidden'], 403),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('HTTP 403 (token lacks access to this private repo — needs `repo` scope)')
            ->assertExitCode(0);
    }

    /** @param array<string,mixed> $extra */
    private function writePromoteConfig(array $extra, bool $withGithubTokenFile): void
    {
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => array_merge(['board_id' => 8, 'stages' => [
                'merged' => 52, 'merged_to_main' => 53,
            ], 'promote_on_release' => true], $extra)],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        if ($withGithubTokenFile) {
            File::ensureDirectoryExists($this->dir.'/github');
            File::put($this->dir.'/github/token', 'ghp_read');
            chmod($this->dir.'/github/token', 0o600);
        }
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'scan',
        ]);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => []]),
            'https://api.github.com/*' => Http::response(['full_name' => 'owner/repo']),
        ] + $this->fakePreload());
    }

    public function test_check_fails_when_promote_on_release_lacks_a_github_token_file(): void
    {
        // DL-207: the promote leg runs under FPM where GH_TOKEN is absent + the store helper
        // is CLI-only, so only a placed token FILE works. No file ⇒ the leg is inert at runtime.
        // Since card#11201 the `github.token_file` leg says so for every file consumer, and FAILs.
        $this->writePromoteConfig([], withGithubTokenFile: false);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('promote-on-release (DL-207) on owner/repo')
            ->assertExitCode(1);
    }

    public function test_check_warns_when_promote_on_release_maps_shipped_and_released_to_one_stage(): void
    {
        // DL-207: shipped === released ⇒ the promote is a no-op (nothing to move).
        $this->writePromoteConfig(['stages' => ['merged' => 52, 'merged_to_main' => 52]], withGithubTokenFile: true);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('stages.merged and stages.merged_to_main are the same stage')
            ->assertExitCode(0);
    }

    public function test_check_is_quiet_about_promote_on_release_when_token_file_present_and_stages_distinct(): void
    {
        $this->writePromoteConfig([], withGithubTokenFile: true);

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('FAIL: github token file')
            ->doesntExpectOutputToContain('stages.merged and stages.merged_to_main are the same stage')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_the_writeback_token_sees_zero_cards(): void
    {
        $this->placeUsableGithubTokenFile();
        // DL-026: a 200 + empty board read = blind/degraded token (user not a
        // board member / wrong board_id). bridge:check must surface it LOUDLY at
        // config time, but stay a warning (exit 0) — an empty new board is legit.
        $this->writeWritebackWithToken();
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => []])] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('sees 0 cards on board 8')
            ->assertExitCode(0);
    }

    public function test_check_reports_visible_card_count_when_token_can_see_the_board(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeWritebackWithToken();
        // DL-029: the visibility probe reads the DL-146 pagination meta.total.
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => [['id' => 1]], 'meta' => ['total' => 2]])] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('sees 2 card(s) on board 8')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_a_board_exceeds_the_scan_ceiling_in_scan_mode(): void
    {
        $this->placeUsableGithubTokenFile();
        // DL-029: in scan mode (default), a board larger than the scan ceiling would
        // silently miss correlations — bridge:check surfaces it (warn, not fail) and
        // points at BRIDGE_WRITEBACK_CORRELATION=ref. The probe reads meta.total, so
        // there's no need to fake thousands of rows.
        $this->writeWritebackWithToken();
        $over = KanbanClient::SEARCH_LIMIT * KanbanClient::MAX_PAGES + 1;
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => [['id' => 1]], 'meta' => ['total' => $over]])] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('beyond the scan ceiling')
            ->assertExitCode(0);
    }

    public function test_check_reports_a_failed_board_read_as_unvalidated(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeWritebackWithToken();
        Http::fake(['*/tasks/search.json*' => Http::response(['error' => 'forbidden'], 403)]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('could not read board 8')
            ->assertExitCode(0);
    }

    public function test_check_confirms_by_ref_reachable_in_ref_mode(): void
    {
        $this->placeUsableGithubTokenFile();
        // DL-031: ref is the default; bridge:check probes by-ref reachability.
        $this->writeWritebackWithToken();
        config(['bridge.writeback.correlation' => 'ref']);
        Http::fake([
            '*/tasks/by-ref.json*' => Http::response(['data' => []]),                       // route exists
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1]], 'meta' => ['total' => 1]]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('by-ref reachable')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_ref_mode_but_kanban_lacks_by_ref(): void
    {
        $this->placeUsableGithubTokenFile();
        // DL-031: the safety net for the ref default — a kanban predating by-ref
        // (404 on the route) would 404 every correlation. Warn loudly (exit 0).
        $this->writeWritebackWithToken();
        config(['bridge.writeback.correlation' => 'ref']);
        Http::fake([
            '*/tasks/by-ref.json*' => Http::response(['message' => 'Not Found'], 404),       // route missing
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1]], 'meta' => ['total' => 1]]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('by-ref returned 404')
            ->assertExitCode(0);
    }

    public function test_check_warns_on_dl_card_with_null_source_on_a_shared_board_in_ref_mode(): void
    {
        $this->placeUsableGithubTokenFile();
        // #3399 + DL-174: only on a SHARED board is correlation repo-qualified, so only
        // there does a null-source dl card silently never self-move. Warn (exit 0).
        $this->writeWritebackWithToken(sharedBoard: true);
        config(['bridge.writeback.correlation' => 'ref']);
        Http::fake([
            '*/tasks/by-ref.json*' => Http::response(['data' => []]),
            '*/tasks/search.json*' => Http::response([
                'data' => [['id' => 7, 'payload' => ['dl_number' => 'DL-9001']]],   // no pr_url → source=null
                'meta' => ['total' => 1],
            ]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('card 7 (DL DL-9001)')
            ->assertExitCode(0);   // warn, never fail
    }

    public function test_check_no_null_source_warning_on_a_non_shared_board(): void
    {
        $this->placeUsableGithubTokenFile();
        // DL-174: on a 1:1 board the source qualifier is omitted, so a null-source
        // dl card correlates fine — the #3399 warn must NOT fire (false alarm).
        $this->writeWritebackWithToken();
        config(['bridge.writeback.correlation' => 'ref']);
        Http::fake([
            '*/tasks/by-ref.json*' => Http::response(['data' => []]),
            '*/tasks/search.json*' => Http::response([
                'data' => [['id' => 7, 'payload' => ['dl_number' => 'DL-9001']]],
                'meta' => ['total' => 1],
            ]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('source=null')
            ->assertExitCode(0);
    }

    public function test_check_no_source_warning_when_dl_card_has_a_mapped_pr_url(): void
    {
        $this->placeUsableGithubTokenFile();
        // #3399: a dl_number card whose pr_url yields a source matching a mapped repo
        // (owner/repo) self-moves fine → no source warning.
        $this->writeWritebackWithToken();
        config(['bridge.writeback.correlation' => 'ref']);
        Http::fake([
            '*/tasks/by-ref.json*' => Http::response(['data' => []]),
            '*/tasks/search.json*' => Http::response([
                'data' => [['id' => 7, 'payload' => ['dl_number' => 'DL-9001', 'pr_url' => 'https://github.com/owner/repo/pull/0']]],
                'meta' => ['total' => 1],
            ]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('source=null')
            ->assertExitCode(0);
    }

    public function test_check_no_source_warning_when_dl_card_sources_via_payload_repo(): void
    {
        $this->placeUsableGithubTokenFile();
        // #3399 (review): the kanban derives source from payload.repo too (not just pr_url),
        // so a dl card with `repo` set (no pr_url) self-moves fine → NO false source=null warn.
        $this->writeWritebackWithToken();
        config(['bridge.writeback.correlation' => 'ref']);
        Http::fake([
            '*/tasks/by-ref.json*' => Http::response(['data' => []]),
            '*/tasks/search.json*' => Http::response([
                'data' => [['id' => 7, 'payload' => ['dl_number' => 'DL-9001', 'repo' => 'owner/repo']]],
                'meta' => ['total' => 1],
            ]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('source=null')
            ->assertExitCode(0);
    }

    public function test_check_warns_on_an_orphaned_writeback_mapping(): void
    {
        $this->placeUsableGithubTokenFile();
        // #2162: a writeback.json mapping with no agent running a writeback-emitting
        // classifier subscribed to its github scope is inert — warn (exit 0). The
        // default writeAgent() only subscribes to kanban, so owner/repo is orphaned.
        $this->writeWritebackWithToken();
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => [['id' => 1]], 'meta' => ['total' => 1]])] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('mapping for owner/repo is ORPHANED')
            ->assertExitCode(0);
    }

    public function test_check_warns_on_orphaned_mapping_even_without_a_writeback_client(): void
    {
        $this->placeUsableGithubTokenFile();
        // M1 regression: orphan detection must be INDEPENDENT of the board probe —
        // it must fire even when the writeback client can't be constructed (no
        // api_base_url / token), the half-configured install where it matters most.
        $this->writeAgent();   // kanban-only agent → owner/repo is orphaned
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        Http::fake();   // no token, no api_base_url → make() throws before any HTTP

        $this->artisan('bridge:check')
            ->expectsOutputToContain('mapping for owner/repo is ORPHANED')
            ->assertExitCode(0);
        $this->assertOnlyTheGithubTokenFileReadsWereSent();   // never reached the probe, yet still warned
    }

    public function test_check_no_orphan_warning_when_an_emitting_agent_is_subscribed(): void
    {
        $this->placeUsableGithubTokenFile();
        // An agent running GitHubPrCardMoveClassifier (EmitsWritebackReactions)
        // subscribed to github:owner/repo DRIVES the mapping → not orphaned.
        File::put($this->dir.'/wb-agent.yml',
            "identity:\n  github_user_id: 41000\n"
            ."subscriptions:\n  - provider: github\n    scopes: [\"owner/repo\"]\n"
            ."classifier:\n  class: App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier\n");
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'scan',
        ]);
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => [['id' => 1]], 'meta' => ['total' => 1]])] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('ORPHANED')
            ->assertExitCode(0);
    }

    public function test_check_no_orphan_warning_when_the_agent_scope_and_the_mapping_differ_only_in_case(): void
    {
        $this->placeUsableGithubTokenFile();
        // DL-293 + the card#7124 review, end to end (the agent YAML's scope AND the
        // writeback.json key, through the real CheckCommand derivation). TWO assertions,
        // and the second is the load-bearing one:
        //   (a) the ORPHANED accusation is GONE — the writeback resolves this mapping, so
        //       "no agent drives it" was a config accusation against an install that works;
        //   (b) ⛔ and it is replaced by the SPELLING SPLIT warn, never by SILENCE. The
        //       dispatcher still matches a subscription by exact spelling
        //       (SubscriptionRegistry::subscribedTo), so on this very install every
        //       delivery reaches NO agent. An exit-0 run with nothing said would certify
        //       that healthy — strictly worse than the wrong warn it replaced, and the
        //       DL-265 shape re-minted by the fix meant to close a silent-failure class.
        File::put($this->dir.'/wb-agent.yml',
            "identity:\n  github_user_id: 41000\n"
            ."subscriptions:\n  - provider: github\n    scopes: [\"Owner/Repo\"]\n"
            ."classifier:\n  class: App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier\n");
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'scan',
        ]);
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => [['id' => 1]], 'meta' => ['total' => 1]])] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('ORPHANED')
            ->expectsOutputToContain('SPELLING SPLIT for owner/repo')
            ->assertExitCode(0);
    }

    // --- card#12050: the ORPHANED question asked per writeback LEG ---

    /**
     * A writeback.json with these mappings and no writeback token, so the board probe
     * self-skips and only the config-only legs speak — the mapping check among them.
     *
     * @param  array<string, array<string, mixed>>  $mappings
     */
    private function writeLegMappings(array $mappings): void
    {
        $this->placeUsableGithubTokenFile();
        File::put($this->dir.'/writeback.json', (string) json_encode(['identity_id' => 4242, 'mappings' => $mappings]));
        Http::fake();
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function prMoveLegShapes(): array
    {
        return [
            'top-level stages' => [['board_id' => 8, 'stages' => ['merged' => 52]], 'sets stages,'],
            'an added board only' => [['board_id' => 8, 'boards' => ['9' => ['merged' => 60]]], 'sets boards,'],
            'dependabot cards only' => [['board_id' => 8, 'create_dependabot_cards' => true], 'sets create_dependabot_cards,'],
        ];
    }

    /**
     * `bridge:check`'s output, asserted to exit 0 — every leg here is a WARN or a
     * disclosure, and neither may touch the exit. Read whole rather than through
     * `expectsOutputToContain`, which lets one output line satisfy only one expectation.
     */
    private function legCheckOutput(): string
    {
        $this->assertSame(0, Artisan::call('bridge:check'));

        return Artisan::output();
    }

    /** @param  array<string, mixed>  $mapping */
    #[DataProvider('prMoveLegShapes')]
    public function test_check_warns_the_pr_move_leg_is_orphaned_when_only_a_coordination_classifier_subscribes(array $mapping, string $keys): void
    {
        // The reported shape: the repo's only github subscriber is CoordinationClassifier,
        // which IS a writeback emitter but drives the coord-card leg alone. Before card#12050
        // that read as covered, while every merged PR on the repo left its card in place.
        $this->writeGithubAgent('coord', 'App\\Bridge\\Classifiers\\CoordinationClassifier');
        $this->writeLegMappings(['owner/repo' => $mapping]);

        $out = $this->legCheckOutput();

        $this->assertMatchesRegularExpression('/^WARN: writeback: the PR → card-move leg of the mapping for owner\/repo is ORPHANED — no classifier subscribed to github:owner\/repo drives it, so merged PRs on this repo will not move their cards as they happen$/mu', $out);
        // The keys have readers no subscription is involved in, so the only remedy is to subscribe: the match is the whole line.
        $this->assertStringContainsString("\n  fix: subscribe an agent running App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier (or another classifier implementing App\\Bridge\\Contracts\\DrivesPrCardMoves) to github:owner/repo, then re-run bridge:check\n", $out);
        $this->assertStringContainsString('  detail: the mapping '.$keys, $out);
        $this->assertStringContainsString('Keep `stages` / `boards`: they also feed the board tools\' start and finished columns and `bridge:reconcile`', $out);
        $this->assertStringNotContainsString('mapping for owner/repo is ORPHANED — no agent runs', $out);
    }

    public function test_check_no_leg_warning_when_a_pr_mover_also_subscribes(): void
    {
        $this->writeGithubAgent('coord', 'App\\Bridge\\Classifiers\\CoordinationClassifier');
        $this->writeGithubAgent('wb', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        $this->writeLegMappings(['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]]);

        $out = $this->legCheckOutput();

        // The witness that the mapping check walked this mapping to the end: the
        // mention-vs-closure `ok` fires for every mapping carrying a merge stage.
        $this->assertStringContainsString('moves a card on MERGE only when', $out);
        $this->assertStringNotContainsString('ORPHANED', $out);
    }

    public function test_check_no_leg_warning_for_a_coord_card_only_mapping_served_by_a_coordination_classifier(): void
    {
        $this->writeGithubAgent('coord', 'App\\Bridge\\Classifiers\\CoordinationClassifier', 'coord-message, coord-card-create');
        $this->writeLegMappings([
            'owner/repo' => ['board_id' => 8, 'create_coord_cards' => true, 'coord_card_stage_id' => 21],
            // Orphaned on purpose: its warn witnesses that the check reached the mapping
            // loop, so the absence for owner/repo below is evidence.
            'owner/other' => ['board_id' => 8, 'stages' => ['merged' => 52]],
        ]);

        $out = $this->legCheckOutput();

        $this->assertStringContainsString('mapping for owner/other is ORPHANED', $out);
        $this->assertStringNotContainsString('mapping for owner/repo is ORPHANED', $out);
        $this->assertStringNotContainsString('leg of the mapping for owner/repo', $out);
    }

    public function test_check_warns_the_coord_card_leg_is_orphaned_when_only_a_pr_mover_subscribes(): void
    {
        $this->writeGithubAgent('wb', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        $this->writeLegMappings(['owner/repo' => [
            'board_id' => 8, 'stages' => ['merged' => 52], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
        ]]);

        $out = $this->legCheckOutput();

        $this->assertMatchesRegularExpression('/^WARN: writeback: the coord-card leg of the mapping for owner\/repo is ORPHANED — no classifier subscribed to github:owner\/repo drives it, so no coordination issue on this repo is carded or moved in real time$/mu', $out);
        $this->assertStringContainsString('  fix: subscribe an agent running App\Bridge\Classifiers\CoordinationClassifier (or another classifier implementing App\Bridge\Contracts\DrivesCoordCards) to github:owner/repo', $out);
        $this->assertStringContainsString('  detail: the mapping sets create_coord_cards,', $out);
        $this->assertStringNotContainsString('PR → card-move leg', $out);
    }

    public function test_check_a_mapping_with_no_emitter_at_all_gets_the_whole_mapping_orphan_line_only(): void
    {
        // The pre-card#12050 ORPHANED case still warns, once: a mapping configuring BOTH
        // legs with no emitter subscribed is reported as the whole mapping, not once per leg.
        $this->writeAgent();
        $this->writeLegMappings(['owner/repo' => [
            'board_id' => 8, 'stages' => ['merged' => 52], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
        ]]);

        $out = $this->legCheckOutput();

        $this->assertMatchesRegularExpression('/^WARN: writeback: mapping for owner\/repo is ORPHANED — no agent runs a writeback-emitting classifier/mu', $out);
        $this->assertStringNotContainsString('leg of the mapping for owner/repo', $out);
    }

    public function test_check_cannot_judge_a_leg_when_the_subscribed_emitter_declares_no_leg(): void
    {
        // A custom classifier implementing only the bare EmitsWritebackReactions marker may
        // drive either leg, so the leg is undetermined — never accused, never certified.
        $this->writeGithubAgent('custom', 'Tests\\Fixtures\\WritebackEmittingClassifier');
        $this->writeLegMappings(['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]]);

        $out = $this->legCheckOutput();

        $this->assertMatchesRegularExpression('/^UNVALIDATED: writeback: could NOT determine whether the PR → card-move leg of the mapping for owner\/repo is ORPHANED/mu', $out);
        $this->assertStringContainsString('subscribed to github:owner/repo (Tests\Fixtures\WritebackEmittingClassifier) do not say which writeback leg they drive', $out);
        $this->assertStringContainsString('  fix: in each of these classifiers, implement the marker of each leg it drives (App\Bridge\Contracts\DrivesPrCardMoves for this one)', $out);
        $this->assertStringContainsString('These classifiers implement only the bare', $out);
        $this->assertStringNotContainsString('WARN: writeback: the PR → card-move leg', $out);
    }

    // --- card#4183 (DL-196): event-follows-consumer ---

    private function writeGithubAgent(string $name, string $classifierClass, ?string $familiesLine = null): void
    {
        $yaml = "identity:\n  github_user_id: ".crc32($name)."\n"
            ."subscriptions:\n  - provider: github\n    scopes: [\"owner/repo\"]\n"
            ."classifier:\n  class: {$classifierClass}\n";
        if ($familiesLine !== null) {
            $yaml .= "  config:\n    families: [{$familiesLine}]\n";
        }
        File::put($this->dir.'/'.$name.'.yml', $yaml);
    }

    private function githubEvent(string $eventType, string $delivery): void
    {
        WebhookEvent::create([
            'delivery_id' => $delivery, 'provider' => 'github', 'scope_id' => 'owner/repo',
            'event_type' => $eventType, 'actor_id' => '1', 'payload' => ['x' => 1],
        ]);
    }

    public function test_check_event_consumer_clean_under_the_union_of_two_agents_on_one_scope(): void
    {
        // Load-bearing AIMLA case: github:owner/repo is subscribed by TWO agents —
        // GitHubPrCardMoveClassifier ({pull_request,push}) + CoordinationClassifier
        // with impl-ci-wake ({push,workflow_run}). Observed {pull_request,push,
        // workflow_run} is fully covered by the UNION → CLEAN, no unconsumed warn.
        // A one-per-scope evaluation would false-WARN workflow_run — this locks it.
        $this->writeGithubAgent('wb', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        $this->writeGithubAgent('ci', 'App\\Bridge\\Classifiers\\CoordinationClassifier', 'impl-ci-wake');
        $this->githubEvent('pull_request.opened', 'e1');
        $this->githubEvent('push', 'e2');
        $this->githubEvent('workflow_run.completed', 'e3');

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('no enabled classifier consumes it')
            ->assertExitCode(0);
    }

    public function test_check_event_consumer_warns_on_a_genuinely_unconsumed_event(): void
    {
        // Only GitHubPrCardMoveClassifier ({pull_request,push}) is subscribed, but a
        // workflow_run has ARRIVED for the scope → unconsumed → warn (never fail).
        $this->writeGithubAgent('wb', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        $this->githubEvent('pull_request.opened', 'e1');
        $this->githubEvent('workflow_run.completed', 'e2');

        $this->artisan('bridge:check')
            ->expectsOutputToContain("github:owner/repo has received 'workflow_run' (1x, last")
            ->assertExitCode(0);
    }

    public function test_check_event_consumer_counts_ci_await_as_a_workflow_run_consumer_when_board_tools_are_enabled(): void
    {
        // DL-460 (gap since DL-452): `CiAwaitGate` consumes `workflow_run.completed` for
        // EVERY github scope the install receives, whichever agent subscribes it, once any
        // agent has board tools enabled and so can call `ci_await`. Without it in the
        // consumer list this leg told the operator to drop `workflow_run` from the
        // subscription — which would break `ci_await` on that repo. The same install shape
        // with no board-tools block is the warn case above.
        $this->writeGithubAgent('wb', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        File::append($this->dir.'/wb.yml', "board_tools:\n  transport: ssh\n  board_id: 10\n  swimlane_id: 4\n  create_stage_id: 55\n");
        $this->githubEvent('pull_request.opened', 'e1');
        $this->githubEvent('workflow_run.completed', 'e2');

        // Read the WHOLE output: PendingCommand's line matcher lets an
        // expectsOutputToContain claim the very line a doesntExpect… would have caught.
        Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertStringContainsString('board_tools ssh:', $out, 'the fixture must reach an enabled board-tools block');
        $this->assertStringNotContainsString("has received 'workflow_run'", $out);
    }

    /**
     * card#11283 / DL-461: a SCOPE-LESS-only install (CI tools, no board scope) can call
     * `ci_await`, so `workflow_run` is consumed and the drop warning must not print.
     */
    public function test_check_event_consumer_counts_ci_await_for_a_scope_less_only_install(): void
    {
        $this->writeGithubAgent('wb', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        File::append($this->dir.'/wb.yml', "board_tools:\n  enabled: true\n  transport: ssh\n");
        $this->githubEvent('pull_request.opened', 'e1');
        $this->githubEvent('workflow_run.completed', 'e2');

        Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertStringContainsString('ci_tools: agent wb: block is scope-less', $out, 'the fixture must reach an enabled scope-less block');
        $this->assertStringNotContainsString("has received 'workflow_run'", $out);
    }

    public function test_check_event_consumer_still_warns_on_workflow_run_when_the_only_board_tools_block_is_disabled(): void
    {
        // The other side of the gate above: an `enabled: false` block cannot call
        // `ci_await`, so nothing consumes the arrival and the warn must stand.
        $this->writeGithubAgent('wb', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        File::append($this->dir.'/wb.yml', "board_tools:\n  enabled: false\n");
        $this->githubEvent('pull_request.opened', 'e1');
        $this->githubEvent('workflow_run.completed', 'e2');

        Artisan::call('bridge:check');

        $this->assertStringContainsString("has received 'workflow_run' (1x, last", Artisan::output());
    }

    public function test_check_event_consumer_warn_carries_occurrences_and_last_seen(): void
    {
        // #4321: the observed set is unbounded (retention is event-gated or manual),
        // so a single remediated stray WARNs on every run, indistinguishable from
        // live drift — the occurrence count + last-seen timestamp is the datum that
        // separates them, WITHOUT a recency window (which would let old-but-real
        // drift read CLEAN and invert the false-clean-impossible invariant).
        $this->writeGithubAgent('wb', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        $this->githubEvent('issue_comment.created', 'e1');
        $this->githubEvent('issue_comment.created', 'e2');
        WebhookEvent::query()->where('delivery_id', 'e1')->update(['received_at' => '2026-06-06 08:00:00']);
        WebhookEvent::query()->where('delivery_id', 'e2')->update(['received_at' => '2026-07-01 09:30:00']);

        $this->artisan('bridge:check')
            ->expectsOutputToContain("has received 'issue_comment' (2x, last 2026-07-01 09:30:00 UTC) but no enabled classifier consumes it")
            ->assertExitCode(0);
    }

    public function test_check_event_consumer_silent_when_nothing_has_arrived(): void
    {
        // A github agent subscribed but NO events received yet → nothing dropped →
        // no warn (an empty webhook_events is not a false clean).
        $this->writeGithubAgent('wb', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('no enabled classifier consumes it')
            ->assertExitCode(0);
    }

    public function test_check_event_consumer_disambiguates_an_undeclared_classifier(): void
    {
        // An agent running a classifier that does NOT implement DeclaresConsumedEvents
        // (the default InboxOnlyClassifier) contributes nothing to `consumed` → the
        // observed event lands in unconsumed (a possible FALSE positive). The check
        // co-emits a disambiguation line naming the undeclared classifier.
        $this->writeGithubAgent('legacy', 'App\\Bridge\\Classifiers\\InboxOnlyClassifier');
        $this->githubEvent('pull_request.opened', 'e1');

        $this->artisan('bridge:check')
            ->expectsOutputToContain('does not declare its consumed events')
            ->expectsOutputToContain("has received 'pull_request' (1x, last")
            ->assertExitCode(0);
    }

    public function test_check_event_consumer_withholds_the_verdict_when_a_declaration_throws(): void
    {
        // card#5698, THROUGH THE COMMAND — the only place the catch that mints the
        // tri-state actually runs. Every unit test around this builds
        // `CheckContext::$githubScopeConsumers` by hand, so the arm they exercise is the
        // one this fixture's throw has to reach for them to be about anything.
        //
        // The fixture implements DeclaresConsumedEvents (so the out-of-process
        // probeImplements says true) and throws from consumedEventTypes(), which is the
        // one reachable throw in that block: for()'s failures are pre-empted by
        // AgentClassifierResolvableCheck's probeLoadable.
        $this->writeGithubAgent('wb', UnreadableDeclarationClassifier::class);
        $this->githubEvent('pull_request.opened', 'e1');

        $this->artisan('bridge:check')
            ->expectsOutputToContain('threw when asked which events it consumes')
            ->expectsOutputToContain('could not be determined')
            // The two false claims the swallow used to produce, pinned as absences.
            ->doesntExpectOutputToContain('does not declare its consumed events')
            ->doesntExpectOutputToContain('silently dropped on arrival')
            ->assertExitCode(0);
    }

    // --- card #4354: action-level consumer declarations + the INFO inventory ---

    public function test_check_action_inventory_names_an_observed_action_no_family_declares(): void
    {
        // The motivating gap: coord-card-create declares issues.[opened,reopened]
        // (qualified, DL-198) — an issues.closed arriving on the scope was invisible
        // to the top-level compare. It now surfaces as an aggregated INFO line
        // (never a WARN: GitHub has no per-action unsubscribe), with count+last-seen.
        $this->writeGithubAgent('coord', 'App\\Bridge\\Classifiers\\CoordinationClassifier', "'coord-card-create'");
        $this->githubEvent('issues.opened', 'e1');
        $this->githubEvent('issues.closed', 'e2');
        $this->githubEvent('issues.closed', 'e3');
        WebhookEvent::query()->where('delivery_id', 'e3')->update(['received_at' => '2026-07-02 10:00:00']);
        WebhookEvent::query()->where('delivery_id', 'e2')->update(['received_at' => '2026-07-01 10:00:00']);

        $this->artisan('bridge:check')
            ->expectsOutputToContain("'issues' actions observed but not action-declared by any family: closed (2x, last 2026-07-02 10:00:00 UTC)")
            ->doesntExpectOutputToContain("has received 'issues'")   // the type IS consumed — no top-level WARN
            ->assertExitCode(0);
    }

    public function test_check_action_inventory_silent_when_a_bare_declaration_owns_the_type(): void
    {
        // A bare declaration means the type is OWNED — unlisted actions are
        // deliberate no-ops, not inventory. GitHubPrCardMoveClassifier declares
        // bare pull_request; a pull_request.synchronize must NOT inventory.
        $this->writeGithubAgent('wb', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        $this->githubEvent('pull_request.opened', 'e1');
        $this->githubEvent('pull_request.synchronize', 'e2');

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('actions observed but not action-declared')
            ->assertExitCode(0);
    }

    public function test_check_action_inventory_honors_coord_extra_actions(): void
    {
        // DL-190's per-install allow-list extension IS consumption — an install
        // that added pull_request.synchronize via coord_extra_actions must not see
        // it inventoried (design-review find: the false INFO would land on exactly
        // the installs that customized).
        $yaml = "identity:\n  github_user_id: 77\n"
            ."subscriptions:\n  - provider: github\n    scopes: [\"owner/repo\"]\n"
            ."classifier:\n  class: App\\Bridge\\Classifiers\\CoordinationClassifier\n"
            ."  config:\n    families: [coord-message]\n"
            ."    coord_extra_actions:\n      pull_request: [synchronize]\n";
        File::put($this->dir.'/coord.yml', $yaml);
        $this->githubEvent('pull_request.opened', 'e1');
        $this->githubEvent('pull_request.synchronize', 'e2');
        $this->githubEvent('pull_request.labeled', 'e3');

        $this->artisan('bridge:check')
            ->expectsOutputToContain('actions observed but not action-declared by any family: labeled (1x')
            ->assertExitCode(0);
        // and synchronize is NOT in the line (covered by the extra-action):
        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('synchronize (1x')
            ->assertExitCode(0);
    }

    public function test_check_action_inventory_carries_the_undeclared_classifier_caveat(): void
    {
        // An undeclared classifier might consume an action just as it might a type
        // — the inventory says so instead of asserting a state it cannot back.
        $this->writeGithubAgent('coord', 'App\\Bridge\\Classifiers\\CoordinationClassifier', "'coord-card-create'");
        $this->writeGithubAgent('legacy', 'App\\Bridge\\Classifiers\\InboxOnlyClassifier');
        $this->githubEvent('issues.closed', 'e1');

        $this->artisan('bridge:check')
            ->expectsOutputToContain('possible false inventory')
            ->assertExitCode(0);
    }

    public function test_check_warn_compare_is_unchanged_by_qualified_declarations(): void
    {
        // Projection preserves WARN semantics: a scope with ONLY qualified issues
        // coverage still top-level-consumes issues (no WARN), and a genuinely
        // unconsumed type still WARNs alongside the inventory.
        $this->writeGithubAgent('coord', 'App\\Bridge\\Classifiers\\CoordinationClassifier', "'coord-card-create'");
        $this->githubEvent('issues.opened', 'e1');
        $this->githubEvent('workflow_run.completed', 'e2');

        $this->artisan('bridge:check')
            ->expectsOutputToContain("has received 'workflow_run' (1x, last")
            ->doesntExpectOutputToContain("has received 'issues'")
            ->assertExitCode(0);
    }

    public function test_check_confirms_a_mapping_swimlane_id_that_exists_on_the_board(): void
    {
        $this->placeUsableGithubTokenFile();
        // DL-027: when a mapping pins a swimlane_id, bridge:check validates it
        // against the board's lanes so a deleted/wrong lane is caught at config
        // time rather than as a silent 422-no-op on the first created card.
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'swimlane_id' => 31, 'stages' => ['merged' => 52]]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'scan',
        ]);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/preload.json' => Http::response(['data' => ['swimlanes' => [['id' => 31], ['id' => 32]]]]),
        ]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('swimlane_id 31 ok on board 8')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_a_mapping_swimlane_id_is_not_on_the_board(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'swimlane_id' => 99, 'stages' => ['merged' => 52]]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'scan',
        ]);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/preload.json' => Http::response(['data' => ['swimlanes' => [['id' => 31], ['id' => 32]]]]),
        ]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('swimlane_id 99 not found on board 8')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_a_dependabot_mapping_board_lacks_the_create_payload_custom_fields(): void
    {
        $this->placeUsableGithubTokenFile();
        // #2949: create_dependabot_cards=true but the board is missing a custom
        // field the create payload sets (here pr_url) → every create 422s and is
        // silently swallowed. bridge:check names it at config time (DL-026 posture).
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'create_dependabot_cards' => true, 'stages' => ['merged' => 52]]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'scan',
        ]);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            // Board has pr_number + origin but NOT pr_url.
            '*/boards/8/custom_fields.json' => Http::response(['data' => [['key' => 'pr_number'], ['key' => 'origin']]]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('create_dependabot_cards is on for owner/repo but board 8 is MISSING the custom field(s) pr_url')
            ->assertExitCode(0);
    }

    public function test_check_confirms_a_dependabot_mapping_board_with_all_create_payload_custom_fields(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'create_dependabot_cards' => true, 'stages' => ['merged' => 52]]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'scan',
        ]);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/custom_fields.json' => Http::response(['data' => [['key' => 'pr_number'], ['key' => 'pr_url'], ['key' => 'origin']]]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('create_dependabot_cards custom fields ok on board 8')
            ->assertExitCode(0);
    }

    /** @param array<string,mixed> $extra */
    private function writeCoordAllMapping(array $extra = [], ?string $coordConfigPath = null): void
    {
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => array_merge([
                'board_id' => 8, 'stages' => ['merged' => 52],
                'create_coord_cards' => true, 'coord_card_stage_id' => 21, 'issue_population' => 'all',
            ], $extra)],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'scan',
            // No compare file given ⇒ the install's own roster file stays the setting, which
            // carries no kanban.boards entry: the compare is CANNOT-VERIFY, and the roster leg
            // still reads its seats (DL-450).
            'bridge.coord_config_path' => $coordConfigPath ?? config('bridge.coord_config_path'),
        ]);
    }

    public function test_check_fails_closed_when_issue_population_all_and_board_lacks_issue_number(): void
    {
        // #4553 FAIL-CLOSED: population=all needs the issue_number custom field or every
        // by-ref create 422s permanently AND by-ref correlation can't tell no-match from
        // not-indexed → silent double-card. This is a hard failure, not a warn.
        $this->writeCoordAllMapping();
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/custom_fields.json' => Http::response(['data' => [['key' => 'dl_number']]]),   // no issue_number
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain("issue_population=all for owner/repo but board 8 does not register the 'issue_number' custom field")
            ->assertExitCode(1);
    }

    public function test_check_passes_when_issue_population_all_and_board_registers_issue_number(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeCoordAllMapping();
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/custom_fields.json' => Http::response(['data' => [['key' => 'issue_number'], ['key' => 'issue_url']]]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('issue_number custom field registered on board 8')
            ->assertExitCode(0);   // CANNOT-VERIFY on the compare (no kanban.boards entry) is not a fail
    }

    public function test_check_warns_when_bridge_all_disagrees_with_reconcile_prefixed(): void
    {
        $this->placeUsableGithubTokenFile();
        // The load-bearing DISAGREE: bridge=all + reconcile=prefixed = the non-prefixed
        // no-backstop gap, now checkable rather than silent.
        $coordPath = $this->dir.'/coord.json';
        File::put($coordPath, (string) json_encode(['kanban' => ['boards' => [['board_id' => 8, 'issue_population' => 'prefixed']]]]));
        $this->writeCoordAllMapping(coordConfigPath: $coordPath);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/custom_fields.json' => Http::response(['data' => [['key' => 'issue_number']]]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('DISAGREE on issue_population')
            ->assertExitCode(0);   // warn-never-fail
    }

    public function test_check_reports_issue_population_agreement_when_reconcile_also_all(): void
    {
        $this->placeUsableGithubTokenFile();
        $coordPath = $this->dir.'/coord.json';
        File::put($coordPath, (string) json_encode(['kanban' => ['boards' => [['board_id' => 8, 'issue_population' => 'all']]]]));
        $this->writeCoordAllMapping(coordConfigPath: $coordPath);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/custom_fields.json' => Http::response(['data' => [['key' => 'issue_number']]]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('coord config agrees')
            ->assertExitCode(0);
    }

    public function test_check_fails_closed_when_issue_number_read_throws_under_all(): void
    {
        // A fail-closed invariant that cannot be VERIFIED (the custom-fields read errors)
        // must exit non-zero, not degrade to a warn — else an unverifiable `all` board
        // certifies green and the silent double-card path ships.
        $this->writeCoordAllMapping();
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/custom_fields.json' => Http::response(['error' => 'boom'], 500),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain("could NOT read board 8's custom fields to verify issue_number")
            ->assertExitCode(1);
    }

    public function test_check_fails_closed_for_a_move_only_mapping_missing_issue_number_under_all(): void
    {
        // The preflight is gated on create OR move — a move-only mapping under `all` also
        // correlates non-prefixed cards by-ref, so it needs issue_number too.
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => [
                'board_id' => 8, 'stages' => ['opened' => 50],
                'move_coord_cards' => true, 'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 99,
                'issue_population' => 'all',   // create_coord_cards intentionally OFF
            ]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'scan',
        ]);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/custom_fields.json' => Http::response(['data' => [['key' => 'dl_number']]]),   // no issue_number
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain("board 8 does not register the 'issue_number' custom field")
            ->assertExitCode(1);
    }

    public function test_check_warns_when_population_all_paired_with_scan_correlation(): void
    {
        $this->placeUsableGithubTokenFile();
        // by-ref correlation is only correct in `ref` mode; scan can't repo-disambiguate.
        $this->writeCoordAllMapping();   // helper pins correlation=scan
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/custom_fields.json' => Http::response(['data' => [['key' => 'issue_number']]]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->expectsOutputToContain('BRIDGE_WRITEBACK_CORRELATION is not `ref`')
            ->assertExitCode(0);   // warn, not fail
    }

    public function test_check_skips_the_dependabot_custom_field_probe_when_the_flag_is_off(): void
    {
        $this->placeUsableGithubTokenFile();
        // create_dependabot_cards absent → the mapping never creates cards, so the
        // custom-field requirement does not apply and the probe must not fire.
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'scan',
        ]);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
        ] + $this->fakePreload());

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('create_dependabot_cards custom fields')
            ->assertExitCode(0);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'custom_fields.json'));
    }

    public function test_check_warns_when_started_stage_is_set_without_started_from_stages(): void
    {
        $this->placeUsableGithubTokenFile();
        // #2652: the DL-160 `started` trigger needs BOTH; with only stages.started
        // it's silently inert (refused for lack of a promote-from set).
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['started' => 49]]],
        ]));
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3', 'bridge.writeback.correlation' => 'scan']);
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => []])]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('sets stages.started but not started_from_stages')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_started_from_stages_is_set_without_started_stage(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52], 'started_from_stages' => [46, 47]]],
        ]));
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3', 'bridge.writeback.correlation' => 'scan']);
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => []])]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('sets started_from_stages but not stages.started')
            ->assertExitCode(0);
    }

    public function test_check_no_started_half_config_warning_when_both_are_set(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['started' => 49], 'started_from_stages' => [46, 47]]],
        ]));
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3', 'bridge.writeback.correlation' => 'scan']);
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => []])]);

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('the branch-create `started` trigger (DL-160) needs BOTH')
            ->assertExitCode(0);
    }

    public function test_check_warns_on_a_mapped_stage_id_not_on_the_board(): void
    {
        $this->placeUsableGithubTokenFile();
        // #2652: a typo'd stage id silently 422s the move / never matches the guard.
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52, 'opened' => 9999]]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3', 'bridge.writeback.correlation' => 'scan']);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/preload.json' => Http::response(['data' => ['workflows' => [['stages' => [
                ['id' => 49, 'position' => 1024.0], ['id' => 50, 'position' => 2048.0], ['id' => 52, 'position' => 3072.0],
            ]]]]]),
        ]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('references workflow stage id(s) 9999 not on board 8')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_coord_card_stage_id_is_not_on_the_board(): void
    {
        $this->placeUsableGithubTokenFile();
        // DL-198: a typo'd coord_card_stage_id silently 422s every coord-card create,
        // same class as a mapped stage id not on the board.
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 9999]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3', 'bridge.writeback.correlation' => 'scan']);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/preload.json' => Http::response(['data' => ['workflows' => [['stages' => [
                ['id' => 49, 'position' => 1024.0], ['id' => 50, 'position' => 2048.0], ['id' => 52, 'position' => 3072.0],
            ]]]]]),
        ]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('references workflow stage id(s) 9999 not on board 8')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_create_coord_cards_set_but_identity_id_null(): void
    {
        $this->placeUsableGithubTokenFile();
        // DL-198 R5: the echo-gate guard. Without identity_id a created coord card's
        // task.created echoes back and could self-wake a kanban-triage session.
        // Config-only warn (no board read needed), never fails.
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21]],
        ]));
        Http::fake();   // no token → board probe self-skips; the config-only warn fires regardless

        $this->artisan('bridge:check')
            ->expectsOutputToContain('create_coord_cards but writeback.json has no identity_id')
            ->assertExitCode(0);
    }

    // ---- DL-200: the coord-config cross-config terminal compare ----

    /** Write a writeback.json with the move leg on, + the board fake. Returns nothing. */
    private function writeMoveLegInstall(int $terminalStageId = 53): void
    {
        // An agent that actually DRIVES the move leg: subscribed to github:owner/repo with the
        // coord-card-move family enabled (gate 1), so the mapping isn't orphaned and the DL-204
        // family gate lets the terminal-agreement compare run.
        File::put($this->dir.'/prod-agent.yml', "identity:\n  github_user_id: 555\n"
            ."subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."  - provider: github\n    scopes: [\"owner/repo\"]\n"
            ."classifier:\n  class: App\\Bridge\\Classifiers\\CoordinationClassifier\n"
            ."  config:\n    families: [coord-message, coord-card-move]\n");
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50],
                'move_coord_cards' => true, 'coord_card_stage_id' => 50,
                'coord_card_terminal_stage_id' => $terminalStageId]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3', 'bridge.writeback.correlation' => 'scan']);
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/preload.json' => Http::response(['data' => ['workflows' => [['stages' => [
                ['id' => 50, 'name' => 'In Progress', 'position' => 1024.0],
                ['id' => 53, 'name' => 'Done', 'position' => 2048.0],
                ['id' => 54, 'name' => "Won't Do", 'position' => 3072.0],
            ]]]]]),
        ]);
    }

    /** @param array<string, mixed> $config */
    private function writeCoordConfig(array $config): string
    {
        $p = $this->dir.'/coordination.config.json';
        File::put($p, (string) json_encode($config));
        config(['bridge.coord_config_path' => $p]);

        return $p;
    }

    public function test_check_falls_back_to_the_ambient_coord_config_env_when_no_override_is_set(): void
    {
        $this->placeUsableGithubTokenFile();
        // The getenv() leg. Pinned because it is the ONLY leg that survives
        // `php artisan optimize`: config/bridge.php resolves BRIDGE_COORD_CONFIG_PATH
        // via env(), which config-caching FREEZES at deploy time. If the ambient
        // $COORD_CONFIG were read there too it would freeze to the deploying shell's
        // value (usually nothing) and this "mandatory" compare would report
        // CANNOT-VERIFY forever — present, running, never doing its job. So the ambient
        // fallback MUST be read live at this CLI read-site, and that must not silently
        // regress to an env() lookup in some future tidy-up.
        $this->writeMoveLegInstall(terminalStageId: 53);
        $p = $this->dir.'/ambient-coordination.config.json';
        File::put($p, (string) json_encode(['kanban' => ['boards' => [
            ['key' => 'issues', 'board_id' => 8, 'user_lanes' => ['Now']],
        ]]]));
        config(['bridge.coord_config_path' => null]);   // no per-install override
        putenv("COORD_CONFIG={$p}");

        try {
            // The compare still falls back to the ambient file — and since DL-450 the unset
            // SETTING is itself a FAIL from the roster leg, which never reads the ambient.
            $this->artisan('bridge:check')
                ->expectsOutputToContain('coord config agrees')
                ->expectsOutputToContain('FAIL: agent roster: BRIDGE_COORD_CONFIG_PATH is not set')
                ->assertExitCode(1);
        } finally {
            putenv('COORD_CONFIG');
        }
    }

    public function test_check_prefers_the_per_install_override_over_the_ambient_env(): void
    {
        $this->placeUsableGithubTokenFile();
        // Two installs on one host share ONE ambient $COORD_CONFIG. The .env override
        // must WIN, or a -prod install silently compares against a -dev operator's
        // coordination project and reports a confident, wrong answer.
        $this->writeMoveLegInstall(terminalStageId: 53);
        $override = $this->dir.'/override.json';
        File::put($override, (string) json_encode(['kanban' => ['boards' => [
            ['key' => 'issues', 'board_id' => 8, 'user_lanes' => ['Now']],       // -> "Done" = 53 = agrees
        ]]]));
        $ambient = $this->dir.'/ambient.json';
        File::put($ambient, (string) json_encode(['kanban' => ['boards' => [
            ['key' => 'issues', 'board_id' => 8, 'terminal_columns' => ["Won't Do"]],   // -> 54 = would DISAGREE
        ]]]));
        config(['bridge.coord_config_path' => $override]);
        putenv("COORD_CONFIG={$ambient}");

        try {
            $this->artisan('bridge:check')
                ->expectsOutputToContain('coord config agrees')   // the override won
                ->doesntExpectOutputToContain('DISAGREE')          // the ambient did NOT
                ->assertExitCode(0);
        } finally {
            putenv('COORD_CONFIG');
        }
    }

    public function test_check_agrees_when_the_coord_config_terminal_resolves_to_the_mapped_stage(): void
    {
        $this->placeUsableGithubTokenFile();
        // The lane-model fallback path: the canonical `issues` board declares user_lanes
        // and NO terminal_columns → resolves to "Done" → stage 53 → agrees with the
        // mapping. This is the case a literal terminal_columns read would have MISSED.
        $this->writeMoveLegInstall(terminalStageId: 53);
        $this->writeCoordConfig(['kanban' => ['boards' => [
            ['key' => 'issues', 'board_id' => 8, 'user_lanes' => ['Now', 'Next']],
        ]]]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('coord config agrees')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_the_two_movers_disagree_on_the_terminal(): void
    {
        $this->placeUsableGithubTokenFile();
        // THE case the compare exists for (Q1): the bridge concludes cards into stage 53
        // while the reconcile treats "Won't Do" (54) as terminal → they fight every cycle.
        $this->writeMoveLegInstall(terminalStageId: 53);
        $this->writeCoordConfig(['kanban' => ['boards' => [
            ['key' => 'issues', 'board_id' => 8, 'terminal_columns' => ["Won't Do"]],
        ]]]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('DISAGREE')
            ->assertExitCode(0);   // never fails the bridge (condition (b))
    }

    public function test_check_cannot_verify_when_coord_config_is_absent(): void
    {
        $this->placeUsableGithubTokenFile();
        // Condition (a): a missing input is NOT evidence of agreement — it is evidence
        // we could not ask. Must NOT print "agrees".
        $this->writeMoveLegInstall();
        config(['bridge.coord_config_path' => '/nonexistent/coordination.config.json']);

        // The compare cannot verify; and since DL-450 (round 1) the roster leg FAILS on a file
        // that is absent for every reader, the receiver's user included.
        $this->artisan('bridge:check')
            ->expectsOutputToContain('CANNOT VERIFY')
            ->doesntExpectOutputToContain('coord config agrees')
            ->expectsOutputToContain('there is no coord roster at /nonexistent/coordination.config.json')
            ->assertExitCode(1);
    }

    public function test_check_cannot_verify_when_coord_config_is_malformed(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeMoveLegInstall();
        $p = $this->dir.'/coordination.config.json';
        File::put($p, '{not json');
        config(['bridge.coord_config_path' => $p]);

        // The compare cannot verify; the roster leg reads the same unparseable bytes the
        // receiver would, and FAILS on them (DL-450).
        $this->artisan('bridge:check')
            ->expectsOutputToContain('CANNOT VERIFY')
            ->doesntExpectOutputToContain('coord config agrees')
            ->expectsOutputToContain('is not a JSON object')
            ->assertExitCode(1);
    }

    public function test_check_cannot_verify_when_the_board_has_no_coord_config_entry(): void
    {
        $this->placeUsableGithubTokenFile();
        // The coord config exists but knows nothing about this board — we cannot ask.
        $this->writeMoveLegInstall();
        $this->writeCoordConfig(['kanban' => ['boards' => [
            ['key' => 'issues', 'board_id' => 999, 'user_lanes' => ['Now']],
        ]]]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('CANNOT VERIFY')
            ->doesntExpectOutputToContain('coord config agrees')
            ->assertExitCode(0);
    }

    public function test_check_cannot_verify_when_the_board_resolves_several_terminals(): void
    {
        $this->placeUsableGithubTokenFile();
        // >1 terminal is legal framework-wide, but the MOVER needs exactly one column to
        // write into — so which one it should agree with is genuinely unknowable here.
        $this->writeMoveLegInstall();
        $this->writeCoordConfig(['kanban' => ['boards' => [
            ['key' => 'prs', 'board_id' => 8, 'terminal_columns' => ['Done']],
            ['key' => 'product-tasks', 'board_id' => 8, 'terminal_columns' => ["Won't Do"]],
        ]]]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('CANNOT VERIFY')
            ->doesntExpectOutputToContain('coord config agrees')
            ->assertExitCode(0);
    }

    public function test_check_cannot_verify_when_the_terminal_name_is_not_on_the_board(): void
    {
        $this->placeUsableGithubTokenFile();
        $this->writeMoveLegInstall();
        $this->writeCoordConfig(['kanban' => ['boards' => [
            ['key' => 'issues', 'board_id' => 8, 'terminal_columns' => ['Nonexistent Column']],
        ]]]);

        $this->artisan('bridge:check')
            ->expectsOutputToContain('CANNOT VERIFY')
            ->doesntExpectOutputToContain('coord config agrees')
            ->assertExitCode(0);
    }

    // ---- DL-204 (#4357): the fleet-default no-silent-inert discovery nudge + family gating ----

    public function test_check_warns_when_the_coord_card_move_family_is_enabled_but_the_terminal_is_unset(): void
    {
        $this->placeUsableGithubTokenFile();
        // Gate 1 (coord-card-move family) on, gate 2 inert (no coord_card_terminal_stage_id ⇒ the
        // fleet default resolves move_coord_cards false): issues.closed/reopened are classified but
        // no card moves — silent-inert. The config-only nudge names the activation path.
        $this->writeMoveLegInstall();   // writes the coord-card-move family agent + plumbing
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50], 'coord_card_stage_id' => 50]],
        ]));   // terminal + move flag omitted ⇒ inert

        $this->artisan('bridge:check')
            ->expectsOutputToContain('enables the coord-card-move family but its writeback mapping has no coord_card_terminal_stage_id')
            ->assertExitCode(0);
    }

    public function test_check_does_not_nudge_the_move_leg_for_a_pure_pr_writeback_install(): void
    {
        $this->placeUsableGithubTokenFile();
        // The nudge is scoped to family-enabled scopes — a pure PR-lifecycle writeback (no
        // coord-card-move family) gets NO coord-move noise even with a terminal-less mapping
        // (DL-196 no-false-alarm posture).
        $this->writeGithubAgent('prod-agent', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50]]],
        ]));

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('enables the coord-card-move family')
            ->assertExitCode(0);
    }

    public function test_check_warns_when_the_terminal_is_set_but_the_move_family_is_not_enabled(): void
    {
        $this->placeUsableGithubTokenFile();
        // DL-204 MIRROR silent-inert: gate 2 on (terminal present ⇒ default move_coord_cards true)
        // but gate 1 off (the serving coord agent lacks the coord-card-move family) ⇒ the handler
        // would move but nothing classifies a move ⇒ dead leg. bridge:check must nudge (the
        // adoption-path death — set the terminal but forget the family — DL-204 warns against).
        $this->writeGithubAgent('prod-agent', 'App\\Bridge\\Classifiers\\CoordinationClassifier', 'coord-message, coord-card-create');
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50],
                'coord_card_stage_id' => 50, 'coord_card_terminal_stage_id' => 53]],
        ]));   // terminal present + move flag absent ⇒ default on; family lacks coord-card-move

        $this->artisan('bridge:check')
            ->expectsOutputToContain('no agent enables the coord-card-move family on that scope')
            ->assertExitCode(0);
    }

    // ---- card#6393: the coord-card-relane family's silent-inert shape ----

    public function test_check_warns_when_the_coord_card_relane_family_is_enabled_but_the_lane_model_is_missing(): void
    {
        $this->placeUsableGithubTokenFile();
        // Gate 1 (the coord-card-relane family) on, gate 2 half-configured: `move_coord_cards`
        // is on but no `coord_card_lane_stage_ids`, so there is no lane to move a card into
        // and the classifier emits nothing at all. No other leg reports that silence — a
        // lane-less mapping is valid for every one of them.
        $this->writeGithubAgent('prod-agent', 'App\Bridge\Classifiers\CoordinationClassifier', 'coord-message, coord-card-move, coord-card-relane');
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50],
                'coord_card_stage_id' => 50, 'coord_card_terminal_stage_id' => 53]],
        ]));

        $this->artisan('bridge:check')
            ->expectsOutputToContain('enables the coord-card-relane family but its writeback mapping has no coord_card_lane_stage_ids')
            ->assertExitCode(0);
    }

    public function test_check_names_both_missing_keys_when_the_relane_family_has_neither(): void
    {
        $this->placeUsableGithubTokenFile();
        // A mapping with neither key: the operator is told both once, not one per run.
        // `move_coord_cards` resolves FALSE here through the DL-204 default (no terminal).
        $this->writeGithubAgent('prod-agent', 'App\Bridge\Classifiers\CoordinationClassifier', 'coord-message, coord-card-relane');
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50]]],
        ]));

        $this->artisan('bridge:check')
            ->expectsOutputToContain('has no move_coord_cards / coord_card_lane_stage_ids')
            ->assertExitCode(0);
    }

    public function test_check_does_not_nudge_the_relane_leg_when_the_family_is_not_enabled(): void
    {
        $this->placeUsableGithubTokenFile();
        // The negative the warn above needs to mean anything: the SAME lane-less mapping,
        // with only the move family enabled. The relane advisory is family-scoped, so an
        // install that never opted in gets no relane noise — while the DL-204 arm still
        // speaks, which is the witness that the check reached this mapping at all.
        $this->writeGithubAgent('prod-agent', 'App\Bridge\Classifiers\CoordinationClassifier', 'coord-message, coord-card-move');
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50],
                'coord_card_stage_id' => 50]],
        ]));

        $this->artisan('bridge:check')
            ->expectsOutputToContain('enables the coord-card-move family but its writeback mapping has no coord_card_terminal_stage_id')
            ->doesntExpectOutputToContain('coord-card-relane family')
            ->assertExitCode(0);
    }

    public function test_check_is_silent_about_the_relane_leg_when_both_of_its_keys_are_set(): void
    {
        $this->placeUsableGithubTokenFile();
        // The other direction of the same gate: a fully configured relane install draws no
        // advisory. Without this leg a check that warned unconditionally would satisfy the
        // two above.
        $this->writeGithubAgent('prod-agent', 'App\Bridge\Classifiers\CoordinationClassifier', 'coord-message, coord-card-move, coord-card-relane');
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50],
                'create_coord_cards' => true, 'coord_card_stage_id' => 50, 'coord_card_terminal_stage_id' => 53,
                'coord_card_lane_stage_ids' => ['now' => 40, 'next' => 41, 'later' => 42, 'maybe' => 43]]],
        ]));

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('coord-card-relane family')
            ->assertExitCode(0);
    }

    public function test_check_skips_the_terminal_compare_when_the_move_family_is_not_enabled(): void
    {
        $this->placeUsableGithubTokenFile();
        // Finding-1 gate: after the DL-204 flip move_coord_cards can resolve true from
        // terminal-presence alone. Without the coord-card-move family (gate 1) the leg cannot
        // fire, so the terminal-agreement compare must NOT run and imply the leg is live.
        $this->writeGithubAgent('prod-agent', 'App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier');
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50],
                'coord_card_stage_id' => 50, 'coord_card_terminal_stage_id' => 53]],
        ]));   // move_coord_cards absent + terminal present ⇒ default resolves true, but family off
        $this->writeCoordConfig(['kanban' => ['boards' => [
            ['key' => 'issues', 'board_id' => 8, 'terminal_columns' => ['Done']],
        ]]]);

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('coord config agrees')
            ->doesntExpectOutputToContain('the two movers DISAGREE')
            ->assertExitCode(0);
    }

    public function test_check_does_not_run_the_coord_compare_when_the_move_leg_is_off(): void
    {
        $this->placeUsableGithubTokenFile();
        // Nothing to verify when the leg is off — no CANNOT-VERIFY noise on the
        // overwhelming majority of installs that never enable it.
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50]]],
        ]));
        Http::fake();

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('coord config')
            ->assertExitCode(0);
    }

    public function test_check_skips_the_board_probe_without_a_base_url_and_makes_no_request(): void
    {
        $this->placeUsableGithubTokenFile();
        // Guard-lock (S3): the probe block IS reached (writeback.json + mapping),
        // but with no api_base_url the factory throws → the probe self-skips and
        // must make NO stray network call. Locks the base-url guard so a refactor
        // that drops it fails here.
        $this->writeAgent();
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        // Explicitly unset api_base_url (the dev .env populates it) → the factory
        // throws ConfigException → the probe self-skips, no network call.
        config(['bridge.providers.kanban.api_base_url' => null]);
        Http::fake();

        // With no kanban host the roster's ids cannot be keyed, which the roster leg FAILS on
        // (DL-450) — the probe's own skip is what this test is about, and it is unchanged.
        $this->artisan('bridge:check')
            ->expectsOutputToContain("skipped board-visibility probe, so whether the writeback token sees the mapped boards is NOT known\n  fix: correct what the detail names (a person, never an agent, places a token); after a change to .env, run `php artisan config:cache` again if the config is cached, and re-run bridge:check as the user the receiver runs as")
            ->expectsOutputToContain('names no kanban host')
            ->assertExitCode(1);

        $this->assertOnlyTheGithubTokenFileReadsWereSent();
    }

    public function test_check_warns_on_group_accessible_config_dir(): void
    {
        // DL-014: the config dir holds secrets → warn (not fail) if it's not 0700.
        $this->writeAgent();
        chmod($this->dir, 0o755);
        $this->artisan('bridge:check')
            ->expectsOutputToContain('group/world-accessible')
            ->assertExitCode(0);
    }

    public function test_inbox_collapses_duplicate_ids_on_read(): void
    {
        // DL-012: the writer is append-only, so a partial-staging redelivery can
        // leave two lines with the same id — bridge:inbox must surface it once.
        File::ensureDirectoryExists($this->dir.'/state');
        File::put($this->dir.'/state/inbox.jsonl',
            json_encode(['id' => 'e:agent:0', 'ts' => 1.0, 'kind' => 'new_card', 'summary' => 'dup'])."\n".
            json_encode(['id' => 'e:agent:0', 'ts' => 1.0, 'kind' => 'new_card', 'summary' => 'dup'])."\n",
        );

        // ⛔ ASSERT THE OCCURRENCE COUNT, not that the output mentions the kind. Neither
        // of the two assertions below can distinguish one rendering from two: the cursor
        // advance array_unique()s its ids, so it records ONE id either way, and
        // expectsOutputToContain() is satisfied by a doubled line. Measured by mutation —
        // drop the `isset($ids[$id])` collapse from BridgePaths::unseenInboxLines() and
        // this test passed, which is what made it a name rather than a guard (card#7332).
        $this->assertSame(0, Artisan::call('bridge:inbox', ['--hook-format' => 'plain']));
        $this->assertSame(1, substr_count(Artisan::output(), 'new_card'), 'a duplicate id must be surfaced ONCE');

        // Surfaced once → cursor records exactly one id; a second run is silent.
        $this->assertSame(['e:agent:0'], json_decode((string) File::get($this->dir.'/state/inbox-seen.json'), true));
        $this->artisan('bridge:inbox', ['--hook-format' => 'plain'])->doesntExpectOutputToContain('new_card')->assertExitCode(0);
    }

    public function test_prune_deletes_events_and_dispatches_older_than(): void
    {
        $old = $this->event();
        $old->received_at = now()->subDays(40);
        $old->save();
        AgentDispatch::create(['webhook_event_id' => $old->id, 'agent_name' => 'prod-agent']);

        $recent = WebhookEvent::create([
            'delivery_id' => 'evt-2', 'provider' => 'kanban', 'scope_id' => '5',
            'event_type' => 'task.created', 'actor_id' => '1', 'payload' => ['x' => 1],
        ]);

        $this->artisan('bridge:prune', ['--older-than' => '30d'])->assertExitCode(0);

        $this->assertNull(WebhookEvent::find($old->id));                 // deleted
        $this->assertSame(0, AgentDispatch::where('webhook_event_id', $old->id)->count());   // cascade
        $this->assertNotNull(WebhookEvent::find($recent->id));           // recent kept
    }

    public function test_prune_deletes_tracked_ci_runs_settled_head_cancelled_wait_and_once_delivery_records_older_than(): void
    {
        $run = ['repo' => 'octo/w', 'repo_name' => 'octo/w', 'head_sha' => str_repeat('a', 40), 'workflow' => 'CI', 'event' => 'push', 'status' => 'completed', 'html_url' => ''];
        DB::table('ci_head_runs')->insert([$run + ['run_id' => 1, 'created_at' => now()->subDays(40), 'updated_at' => now()->subDays(40)], $run + ['run_id' => 2, 'created_at' => now()->subDays(40), 'updated_at' => now()]]);
        $settled = ['agent' => 'a', 'repo' => 'octo/w', 'head_sha' => str_repeat('a', 40)];
        DB::table('ci_head_settlements')->insert([$settled + ['fingerprint' => str_repeat('1', 40), 'created_at' => now()->subDays(40)], $settled + ['fingerprint' => str_repeat('2', 40), 'created_at' => now()]]);

        $cancelled = ['agent' => 'a', 'repo' => 'octo/w'];
        DB::table('ci_await_cancellations')->insert([$cancelled + ['head_sha' => str_repeat('a', 40), 'created_at' => now()->subDays(40)], $cancelled + ['head_sha' => str_repeat('b', 40), 'created_at' => now()]]);

        $claim = ['agent' => 'a', 'holder' => 'push', 'webhook_event_id' => 1];
        DB::table('dispatch_once_claims')->insert([$claim + ['once_key' => 'k-old', 'created_at' => now()->subDays(40)], $claim + ['once_key' => 'k-new', 'created_at' => now()]]);

        $this->artisan('bridge:prune', ['--older-than' => '30d'])
            ->expectsOutputToContain('tracked CI runs, settled-head, cancelled-wait and once-delivery records older than 30d: 4 deleted')
            ->assertExitCode(0);

        $this->assertSame([2], DB::table('ci_head_runs')->pluck('run_id')->map(fn ($v): int => (int) $v)->all(), 'a run touched inside the window is kept');
        $this->assertSame([str_repeat('2', 40)], DB::table('ci_head_settlements')->pluck('fingerprint')->all());
        $this->assertSame([str_repeat('b', 40)], DB::table('ci_await_cancellations')->pluck('head_sha')->all(), 'a cancel inside the window is kept');
        $this->assertSame(['k-new'], DB::table('dispatch_once_claims')->pluck('once_key')->all(), 'a claim inside the window is kept');
    }

    public function test_prune_nulls_payloads_older_than_keeping_the_row(): void
    {
        $e = $this->event();
        $e->received_at = now()->subDays(10);
        $e->save();

        $this->artisan('bridge:prune', ['--null-payloads-older-than' => '7d'])->assertExitCode(0);

        $e->refresh();
        $this->assertNotNull($e->id);          // row kept (dedup gate + audit)
        $this->assertNull($e->payload);        // body shed
    }

    public function test_prune_trims_inbox_lines_and_seen_cursor(): void
    {
        File::ensureDirectoryExists($this->dir.'/state');
        $oldTs = (float) now()->subDays(40)->format('U.u');
        $newTs = (float) now()->format('U.u');
        File::put($this->dir.'/state/inbox.jsonl',
            json_encode(['id' => 'old:0', 'ts' => $oldTs, 'kind' => 'x', 'summary' => 'old'])."\n".
            json_encode(['id' => 'new:0', 'ts' => $newTs, 'kind' => 'x', 'summary' => 'new'])."\n",
        );
        File::put($this->dir.'/state/inbox-seen.json', json_encode(['old:0', 'new:0']));

        $this->artisan('bridge:prune', ['--older-than' => '30d'])->assertExitCode(0);

        $remaining = array_column(BridgePaths::readJsonl($this->dir.'/state/inbox.jsonl'), 'id');
        $this->assertSame(['new:0'], $remaining);                        // old line trimmed
        $this->assertSame(['new:0'], json_decode((string) File::get($this->dir.'/state/inbox-seen.json'), true));   // seen bounded
    }

    public function test_prune_bounds_a_shared_layout_per_agent_seen_cursor(): void
    {
        // Positive control for the DL-012 retention gap: under shared layout,
        // bridge:inbox --agent=pm advances inbox-seen-pm.json while reading the
        // SHARED inbox.jsonl (no inbox-pm.jsonl on disk). The old prune paired
        // seen-cursors to inbox FILES, so inbox-seen-pm.json had nothing to pair
        // with and grew unbounded — prune must bound it against the surviving ids.
        File::ensureDirectoryExists($this->dir.'/state');
        $oldTs = (float) now()->subDays(40)->format('U.u');
        $newTs = (float) now()->format('U.u');
        File::put($this->dir.'/state/inbox.jsonl',
            json_encode(['id' => 'old:pm:0', 'ts' => $oldTs, 'agent' => 'pm', 'kind' => 'x', 'summary' => 'old'])."\n".
            json_encode(['id' => 'new:pm:0', 'ts' => $newTs, 'agent' => 'pm', 'kind' => 'x', 'summary' => 'new'])."\n",
        );
        // pm's per-agent cursor (advanced by prior shared-layout --agent=pm runs).
        // No inbox-pm.jsonl exists — that is the whole point of the gap.
        File::put($this->dir.'/state/inbox-seen-pm.json', json_encode(['old:pm:0', 'new:pm:0']));

        $this->artisan('bridge:prune', ['--older-than' => '30d'])->assertExitCode(0);

        $remaining = array_column(BridgePaths::readJsonl($this->dir.'/state/inbox.jsonl'), 'id');
        $this->assertSame(['new:pm:0'], $remaining);                     // shared inbox trimmed (harness sanity)
        // The aged-out id is bounded out of pm's cursor even with no paired inbox file.
        $this->assertSame(['new:pm:0'], json_decode((string) File::get($this->dir.'/state/inbox-seen-pm.json'), true));
    }

    public function test_prune_dry_run_leaves_per_agent_seen_cursor_untouched(): void
    {
        File::ensureDirectoryExists($this->dir.'/state');
        $oldTs = (float) now()->subDays(40)->format('U.u');
        File::put($this->dir.'/state/inbox.jsonl',
            json_encode(['id' => 'old:pm:0', 'ts' => $oldTs, 'agent' => 'pm', 'kind' => 'x', 'summary' => 'old'])."\n");
        File::put($this->dir.'/state/inbox-seen-pm.json', json_encode(['old:pm:0']));

        $this->artisan('bridge:prune', ['--older-than' => '30d', '--dry-run' => true])->assertExitCode(0);

        // Dry-run changes nothing: the would-be-pruned cursor id survives.
        $this->assertSame(['old:pm:0'], json_decode((string) File::get($this->dir.'/state/inbox-seen-pm.json'), true));
    }

    public function test_prune_dry_run_changes_nothing(): void
    {
        $old = $this->event();
        $old->received_at = now()->subDays(40);
        $old->save();

        $this->artisan('bridge:prune', ['--older-than' => '30d', '--dry-run' => true])->assertExitCode(0);

        $this->assertNotNull(WebhookEvent::find($old->id));   // still there
    }

    public function test_prune_requires_a_window(): void
    {
        $this->artisan('bridge:prune')->assertExitCode(1);
    }

    public function test_prune_rejects_an_absurd_window_without_deleting(): void
    {
        // A 20-digit value would overflow now()->subDays() into a FUTURE cutoff
        // and wipe everything — it must be rejected, changing nothing.
        $old = $this->event();
        $old->received_at = now()->subDays(40);
        $old->save();

        $this->artisan('bridge:prune', ['--older-than' => '99999999999999999999d'])->assertExitCode(1);
        $this->assertNotNull(WebhookEvent::find($old->id));
    }

    // --- card#4322 (DL-199): retention characterization ---
    // The window parser is the only input guard on a destructive command, and
    // the inbox trim's fail-open is the kind of subtlety an extraction drops
    // silently. Both get pinned here before the logic moves to a service.

    /**
     * @return array<string, array{string, bool}>
     */
    public static function retentionWindowCases(): array
    {
        return [
            'plain days' => ['30', true],
            'd suffix' => ['30d', true],
            'minimum' => ['1', true],
            'cap boundary' => ['36500', true],
            'one past the cap' => ['36501', false],
            'zero' => ['0', false],
            'negative' => ['-1', false],
            'non-numeric' => ['abc', false],
            'fractional' => ['1.5', false],
            'leading space' => [' 30', false],
            'double suffix' => ['30dd', false],
            'absurd overflow' => ['99999999999999999999', false],
        ];
    }

    #[DataProvider('retentionWindowCases')]
    public function test_prune_window_parser_accepts_only_1_to_36500_days(string $window, bool $accepted): void
    {
        $run = $this->artisan('bridge:prune', ['--older-than' => $window]);
        if (! $accepted) {
            $run->expectsOutputToContain('must be a number of days between 1 and 36500');
        }
        $run->assertExitCode($accepted ? 0 : 1);
    }

    public function test_prune_window_parser_guards_the_null_payloads_leg_too(): void
    {
        // Same guard, second leg: an extraction that validates only --older-than
        // leaves this one able to overflow into a future cutoff and null every row.
        $this->artisan('bridge:prune', ['--null-payloads-older-than' => '36501'])
            ->expectsOutputToContain('must be a number of days between 1 and 36500')
            ->assertExitCode(1);
    }

    public function test_prune_runs_the_first_leg_before_parsing_the_second(): void
    {
        // Pre-existing behavior, pinned because the DL-199 extraction could silently
        // "improve" it: each leg parses and RUNS before the next is parsed, so a valid
        // --older-than followed by an invalid --null-payloads-older-than deletes first,
        // THEN fails. Partial-apply-on-invalid-input is a wart, but changing it is a
        // behavior change that must be its own declared decision — not a refactor's
        // side effect. If this test reds, the extraction changed the ordering.
        $old = $this->event();
        $old->received_at = now()->subDays(40);
        $old->save();

        $this->artisan('bridge:prune', ['--older-than' => '30d', '--null-payloads-older-than' => 'bogus'])
            ->assertExitCode(1);

        $this->assertNull(WebhookEvent::find($old->id));   // leg 1 ALREADY deleted it
    }

    public function test_prune_treats_an_empty_window_as_absent_not_invalid(): void
    {
        // strOption() coerces '' → null, so an empty window falls through to the
        // "specify a window" refusal rather than the parser's range error.
        $this->artisan('bridge:prune', ['--older-than' => ''])
            ->expectsOutputToContain('specify --older-than')
            ->assertExitCode(1);
    }

    public function test_prune_keeps_an_inbox_line_with_no_numeric_ts(): void
    {
        // Fail-open (DL-012): a line that can't be aged is never dropped — only
        // the sibling with a parseable, aged ts goes.
        File::ensureDirectoryExists($this->dir.'/state');
        $oldTs = (float) now()->subDays(40)->format('U.u');
        File::put($this->dir.'/state/inbox.jsonl',
            json_encode(['id' => 'aged:0', 'ts' => $oldTs, 'kind' => 'x', 'summary' => 'aged'])."\n"
            .json_encode(['id' => 'no-ts:0', 'kind' => 'x', 'summary' => 'no ts key'])."\n"
            .json_encode(['id' => 'bad-ts:0', 'ts' => 'not-a-number', 'kind' => 'x', 'summary' => 'unparseable ts'])."\n",
        );

        $this->artisan('bridge:prune', ['--older-than' => '30d'])->assertExitCode(0);

        $this->assertSame(
            ['no-ts:0', 'bad-ts:0'],
            array_column(BridgePaths::readJsonl($this->dir.'/state/inbox.jsonl'), 'id'),
        );
    }

    public function test_prune_dry_run_leaves_the_inbox_and_seen_cursor_untouched(): void
    {
        // test_prune_dry_run_changes_nothing covers the DB leg only; the file leg
        // rewrites state on disk, so it needs its own proof — and it must still
        // REPORT the count it would have removed.
        File::ensureDirectoryExists($this->dir.'/state');
        $oldTs = (float) now()->subDays(40)->format('U.u');
        $inbox = json_encode(['id' => 'old:0', 'ts' => $oldTs, 'kind' => 'x', 'summary' => 'old'])."\n";
        $seen = (string) json_encode(['old:0']);
        File::put($this->dir.'/state/inbox.jsonl', $inbox);
        File::put($this->dir.'/state/inbox-seen.json', $seen);

        $this->artisan('bridge:prune', ['--older-than' => '30d', '--dry-run' => true])
            ->expectsOutputToContain('1 removed')
            ->assertExitCode(0);

        $this->assertSame($inbox, File::get($this->dir.'/state/inbox.jsonl'));
        $this->assertSame($seen, File::get($this->dir.'/state/inbox-seen.json'));
    }

    public function test_check_fails_on_invalid_inbox_layout(): void
    {
        $this->writeAgent();
        config(['bridge.inbox_layout' => 'bogus']);
        $this->artisan('bridge:check')
            ->expectsOutputToContain('BRIDGE_INBOX_LAYOUT')
            ->assertExitCode(1);
    }

    public function test_check_fails_on_cross_user_group_without_per_agent_layout(): void
    {
        $this->writeAgent();
        // group read under shared/both would expose the shared inbox → refused.
        config(['bridge.inbox_group' => 'agent-bridge', 'bridge.inbox_layout' => 'both']);
        $this->artisan('bridge:check')
            ->expectsOutputToContain('per-agent')
            ->assertExitCode(1);
    }

    public function test_check_passes_with_per_agent_layout_and_group(): void
    {
        $this->writeAgent();
        config(['bridge.inbox_group' => 'agent-bridge', 'bridge.inbox_layout' => 'per-agent']);
        $this->artisan('bridge:check')->assertExitCode(0);
    }

    public function test_check_fails_on_unresolvable_classifier_fqcn(): void
    {
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."classifier:\n  class: 'App\\Bridge\\Classifiers\\NoSuchClassifier'\n");

        // A bad FQCN would be a dispatch error; bridge:check catches it early.
        $this->artisan('bridge:check')->assertExitCode(1);
    }

    public function test_check_fails_on_malformed_receiver_url(): void
    {
        $this->writeAgent();
        config(['bridge.receiver_base_url' => 'not a url']);
        $this->artisan('bridge:check')
            ->expectsOutputToContain('receiver_base_url')
            ->assertExitCode(1);
    }

    public function test_check_fails_on_unknown_treat_as_signal_name(): void
    {
        $this->writeAgent();   // prod-agent
        File::put($this->dir.'/pm.yml', "subscriptions:\n  - provider: kanban\n    scopes: [6]\n"
            ."echo_suppression:\n  treat_as_signal: [ghost]\n");

        // 'ghost' has no config → fail-closed (would 5xx at dispatch); caught at preflight.
        $this->artisan('bridge:check')
            ->expectsOutputToContain('treat_as_signal')
            ->assertExitCode(1);
    }

    /** One unparseable YAML is one FAIL, also when another agent and the default agent name it. */
    public function test_check_reports_a_config_that_did_not_parse_once_and_still_fails(): void
    {
        File::put($this->dir.'/pm.yml', "subscriptions:\n  - provider: kanban\n    scopes: [6]\n"
            ."echo_suppression:\n  treat_as_signal: [broken]\n");
        File::put($this->dir.'/broken.yml', "subscriptions: [\n");
        config(['bridge.default_agent' => 'broken']);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertSame(1, substr_count($out, 'FAIL: '), $out);
        $this->assertStringContainsString('FAIL: agent config broken: ', $out);
        $this->assertStringContainsString('  fix: correct broken.yml in the config dir', $out);
        $this->assertStringNotContainsString('no matching', $out);
    }

    public function test_check_does_not_call_the_default_agent_missing_when_the_config_dir_is_unusable(): void
    {
        config(['bridge.config_dir' => $this->dir.'/absent', 'bridge.default_agent' => 'prod-agent']);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('FAIL: config dir is not usable', $out);
        $this->assertStringNotContainsString('BRIDGE_DEFAULT_AGENT', $out);
    }

    public function test_check_reports_a_config_dir_that_cannot_be_listed_and_not_a_missing_default_agent(): void
    {
        $this->skipAsRoot();
        $configDir = $this->dir.'/unlistable-config';
        File::ensureDirectoryExists($configDir);
        File::put($configDir.'/prod-agent.yml', "subscriptions: []\n");
        config(['bridge.config_dir' => $configDir, 'bridge.default_agent' => 'prod-agent']);
        $this->unreadableDir = $configDir;
        chmod($configDir, 0o400);
        clearstatcache(true, $configDir);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertSame(1, substr_count($out, "config dir {$configDir} could not be listed"), $out);
        $this->assertStringContainsString("BRIDGE_DEFAULT_AGENT 'prod-agent' was not checked", $out);
        $this->assertStringNotContainsString('has no matching config', $out);

        chmod($configDir, 0o700);
        clearstatcache(true, $configDir);
        Artisan::call('bridge:check');
        $this->assertStringNotContainsString('could not be listed', Artisan::output());
    }

    public function test_check_warns_on_unknown_default_agent(): void
    {
        $this->writeAgent();
        config(['bridge.default_agent' => 'ghost']);
        $this->artisan('bridge:check')
            ->expectsOutputToContain('BRIDGE_DEFAULT_AGENT')
            ->assertExitCode(0);   // warn, not fail
    }

    public function test_stats_reports_counts(): void
    {
        $event = $this->event();
        AgentDispatch::create(['webhook_event_id' => $event->id, 'agent_name' => 'a', 'processed_at' => now()]);
        AgentDispatch::create(['webhook_event_id' => $event->id, 'agent_name' => 'b', 'error_message' => 'boom']);

        // ⛔ THE COUNTS, which `assertExitCode(0)` alone said nothing about: this test was named
        // for the numbers and asserted only that the command did not crash, so a `bridge:stats`
        // that printed an empty table passed it (card#7471). The fixture is built so the four
        // cells are mutually DISCRIMINATING — a processed row and an errored row, which land in
        // different buckets and sum to a third — rather than four readings of one number.
        $this->assertSame(0, Artisan::call('bridge:stats'));
        $out = Artisan::output();
        ConsoleTable::assertRow($out, 'webhook_events', '1');
        ConsoleTable::assertRow($out, 'agent_dispatches', '2');
        ConsoleTable::assertRow($out, 'processed', '1');
        ConsoleTable::assertRow($out, 'errored (replayable)', '1');
    }

    public function test_stats_still_reports_its_other_counts_when_the_divergence_table_is_absent(): void
    {
        // The install shape this arm exists for: upgraded to the card#7212 release, has not run
        // `php artisan migrate`. Every other table is there; that one is not. Before the arm,
        // the missing table took the WHOLE report down through guardDatabase() — exit 1, no
        // counts at all, and a message blaming DB_HOST for a database that answered fine.
        //
        // ⚑ The table is really dropped, through the migration's own `down()`, and restored in
        // `finally` — a `Schema::drop` open-coded here would be a second spelling of the DDL,
        // and DDL commits the RefreshDatabase transaction, so an unrestored drop takes the
        // table away from every later test in the run.
        $this->event();
        $file = glob(database_path('migrations/*_create_writeback_board_divergences_table.php'));
        $this->assertCount(1, $file, 'the divergence migration has been renamed or split');
        $migration = require $file[0];

        $migration->down();
        try {
            $this->assertSame(0, Artisan::call('bridge:stats'));
            $out = Artisan::output();
        } finally {
            $migration->up();
        }

        $this->assertStringContainsString('webhook_events', $out);
        // NOT the zero: an absent table is a third state, and printing 0 for it would assert
        // that nothing has ever diverged here — which is precisely what nobody measured.
        $this->assertStringContainsString('NOT MEASURED', $out);
        $this->assertStringContainsString('php artisan migrate', $out);
    }

    public function test_inspect_shows_event_or_fails(): void
    {
        $event = $this->event();
        $this->artisan('bridge:inspect', ['id' => $event->id])
            ->expectsOutputToContain('evt-1')
            ->assertExitCode(0);

        $this->artisan('bridge:inspect', ['id' => 99999])->assertExitCode(1);
    }

    public function test_inspect_says_what_a_delivered_row_does_and_does_not_evidence(): void
    {
        // card#9172. `bridge:inspect` renders the STORED outcome verbatim, and `delivered`
        // there reads as "the seat got it" while the bridge only ever held "every handler
        // returned". A `channel_push` leg is unconfirmed — but the ledger records no handler
        // identity, so this table CANNOT relabel per row without inventing which legs ran.
        // It states what the word covers instead, and says the row cannot answer per leg.
        //
        // ⛔ THE POINTER IS PINNED, NOT JUST THE HEDGE. The legend's job is to send an
        // operator somewhere that CAN answer, and its first cut sent them to the aggregate
        // `bridge dispatch:` line and to a `bridge channel_push:` line that is not written
        // when the push raised early. `kanban_move_card: moved` is asserted below because
        // it is the line that actually evidences a confirmed leg.
        //
        // ⛔ NOT PRINTED OVER A TABLE WITH NO DELIVERED ROW, which is what makes the legend
        // a reading of the rows rather than a banner: the dropped-only arm below is the
        // discriminator, and a legend hard-coded into every run reds there.
        $this->writeAgent();
        $event = $this->event();
        AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => 'prod-agent',
            'processed_at' => now(), 'outcome' => AgentDispatch::OUTCOME_DELIVERED,
        ]);

        $this->assertSame(0, Artisan::call('bridge:inspect', ['id' => $event->id]));
        $out = Artisan::output();
        $this->assertStringContainsString('delivered', $out);                     // the stored value still prints
        $this->assertStringContainsString('`channel_push` leg is UNCONFIRMED', $out);
        $this->assertStringContainsString('not a read receipt', $out);
        $this->assertStringContainsString('records no handler identity', $out);
        // the line an operator is sent to must be one that can answer
        $this->assertStringContainsString('kanban_move_card: moved', $out);

        $dropped = WebhookEvent::create([
            'delivery_id' => 'evt-dropped', 'provider' => 'kanban', 'scope_id' => '5',
            'event_type' => 'task.created', 'actor_id' => '999', 'payload' => ['subject_id' => 43],
        ]);
        AgentDispatch::create([
            'webhook_event_id' => $dropped->id, 'agent_name' => 'prod-agent',
            'processed_at' => now(), 'outcome' => AgentDispatch::OUTCOME_DROPPED, 'reason' => 'echo',
        ]);

        $this->assertSame(0, Artisan::call('bridge:inspect', ['id' => $dropped->id]));
        $droppedOut = Artisan::output();
        $this->assertStringContainsString('dropped', $droppedOut);
        $this->assertStringNotContainsString('`channel_push` leg is UNCONFIRMED', $droppedOut);
    }

    public function test_replay_reprocesses_an_errored_dispatch(): void
    {
        $this->writeAgent();
        $event = $this->event();
        AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => 'prod-agent', 'error_message' => 'old failure',
        ]);

        $this->artisan('bridge:replay', ['id' => $event->id])->assertExitCode(0);

        $dispatch = AgentDispatch::where('agent_name', 'prod-agent')->firstOrFail();
        $this->assertNotNull($dispatch->processed_at);   // re-ran and succeeded
        $this->assertNull($dispatch->error_message);
    }

    public function test_replay_refuses_an_event_whose_payload_retention_nulled(): void
    {
        // ⛔ THE FABRICATION THIS CLOSES, MEASURED ON THIS EXACT FIXTURE BEFORE THE GUARD
        // EXISTED: `bridge:replay` printed `replayed event 1` at rc 0, appended
        // `{"kind":"new_card","subject_id":"","summary":"new card by 999: <unnamed>", …}`
        // to the agent's DURABLE inbox.jsonl (and on an event-driven seat would have woken
        // it with that), and stamped the errored dispatch `delivered` with its
        // error_message cleared — erasing the only record of the original failure. Nothing
        // threw: `InboxOnlyClassifier` builds a perfectly valid Intent from `[]`.
        //
        // TWO EVENTS, NOT ONE, and the intact one is not decoration. The load-bearing
        // assertion here is an ABSENCE (no inbox line), which a fixture that simply never
        // reaches the inbox would satisfy for the wrong reason. The intact event proves in
        // the same run that this install DOES stage a line when it has a payload, so the
        // absence is attributable to the guard.
        $this->writeAgent();
        $inbox = $this->dir.'/state/inbox.jsonl';

        $intact = $this->event();
        $nulled = WebhookEvent::create([
            'delivery_id' => 'evt-2', 'provider' => 'kanban', 'scope_id' => '5',
            'event_type' => 'task.created', 'actor_id' => '999',
            'payload' => ['subject_id' => 43, 'board_id' => 5, 'payload' => ['name' => 'Aged out']],
        ]);
        // Through the model, so the column is nulled the way RetentionService nulls it.
        $nulled->payload = null;
        $nulled->save();
        $this->assertNull($nulled->fresh()->payload, 'the fixture did not actually null the payload column');

        foreach ([$intact, $nulled] as $event) {
            AgentDispatch::create([
                'webhook_event_id' => $event->id, 'agent_name' => 'prod-agent', 'error_message' => 'old failure',
            ]);
        }

        // The positive control, first: an intact payload still replays and still stages.
        $this->assertSame(0, Artisan::call('bridge:replay', ['id' => $intact->id]));
        $this->assertStringContainsString('Ship it', (string) file_get_contents($inbox));
        $staged = substr_count((string) file_get_contents($inbox), "\n");

        $code = Artisan::call('bridge:replay', ['id' => $nulled->id]);
        $out = Artisan::output();

        $this->assertSame(ReplayCommand::FAILURE, $code, 'a payload-nulled event must REFUSE, not report success');
        $this->assertStringContainsString('BRIDGE_RETENTION_NULL_PAYLOADS_OLDER_THAN', $out);   // the knob
        $this->assertStringContainsString('nulled by retention', $out);                          // the cause
        $this->assertStringNotContainsString('replayed event', $out);

        // Nothing staged, nothing woken: the line count did not move.
        $this->assertSame($staged, substr_count((string) file_get_contents($inbox), "\n"));
        $this->assertStringNotContainsString('<unnamed>', (string) file_get_contents($inbox));

        // And NO LEDGER MUTATION — the guard sits above the --force reset for this reason.
        // The pre-DL-315 path stamped this row `delivered` and cleared `error_message`,
        // which both loses the original failure and makes the row invisible to a later
        // non-`--force` replay.
        $d = AgentDispatch::where('webhook_event_id', $nulled->id)->firstOrFail();
        $this->assertNull($d->processed_at);
        $this->assertNull($d->outcome);
        $this->assertSame('old failure', $d->error_message);
    }

    public function test_replay_force_does_not_reset_the_ledger_before_refusing_a_nulled_payload(): void
    {
        // The refusal has to precede the --force reset, not merely the dispatch: --force
        // nulls processed_at/outcome/reason/error_message as its FIRST act, so a guard
        // placed after it would refuse having already destroyed the row's terminal tuple
        // with no re-run to restore it.
        $this->writeAgent();
        $event = $this->event();
        $event->payload = null;
        $event->save();

        $done = AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => 'prod-agent',
            'processed_at' => now()->subDay(), 'outcome' => AgentDispatch::OUTCOME_DELIVERED,
            'error_message' => 'a handler note worth keeping',
        ]);
        $processedAt = $done->processed_at;

        $this->assertSame(ReplayCommand::FAILURE, Artisan::call('bridge:replay', ['id' => $event->id, '--force' => true]));

        // Asserted NOT-NULL first and by name: a guard placed after the reset makes every
        // line below dereference null, and `Call to a member function on null` names the
        // language, not the defect.
        $d = $done->fresh();
        $this->assertNotNull(
            $d->processed_at,
            '--force reset the ledger BEFORE the payload guard refused — the row\'s terminal tuple is '
            .'destroyed with no re-run to restore it',
        );
        $this->assertTrue($d->processed_at->equalTo($processedAt));
        $this->assertSame(AgentDispatch::OUTCOME_DELIVERED, $d->outcome);
        $this->assertSame('a handler note worth keeping', $d->error_message);
    }

    public function test_inspect_names_a_nulled_payload_instead_of_printing_the_json_literal(): void
    {
        // Inspect does NOT refuse — it dispatches nothing and reconstructs nothing, and the
        // row's metadata is what the operator came for. What it must not do is print the
        // bare literal `null`, which reads as "the upstream sent nothing"; this is the
        // surface reached right after replay turns the operator away, so it has to name
        // the cause. The intact case is asserted in the same test as the discriminator.
        $this->writeAgent();
        $event = $this->event();

        $this->artisan('bridge:inspect', ['id' => $event->id])
            ->expectsOutputToContain('Ship it')
            ->assertExitCode(0);

        $event->payload = null;
        $event->save();

        $this->assertSame(0, Artisan::call('bridge:inspect', ['id' => $event->id]));
        $out = Artisan::output();
        $this->assertStringContainsString('evt-1', $out);                                  // the row still prints
        $this->assertStringContainsString('nulled by retention', $out);
        $this->assertStringContainsString('BRIDGE_RETENTION_NULL_PAYLOADS_OLDER_THAN', $out);
        $this->assertStringContainsString('REFUSES', $out);                                 // names what replay will do
        $this->assertStringNotContainsString('Ship it', $out);
    }

    public function test_stats_does_not_call_a_payload_nulled_errored_dispatch_replayable(): void
    {
        // `errored (replayable)` was a FALSE CLAIM over part of its own count once the
        // DL-315 default shipped: replay REFUSES those rows.
        //
        // ⛔ THE ROW COUNTS ARE DELIBERATELY UNEQUAL — 2 replayable, 1 gone. The first
        // fixture used 1 and 1, which a TRANSPOSITION of the two row values passes green:
        // the assertions were then a claim about the pair of numbers and not about which
        // label carries which. Unequal counts make each label's predicate load-bearing,
        // and still red on the mutation the original was written for (a label that lost
        // its predicate prints 3 in one row and 0 in the other).
        $this->writeAgent();
        $replayable = $this->event();
        $replayableTwo = WebhookEvent::create([
            'delivery_id' => 'evt-3', 'provider' => 'kanban', 'scope_id' => '5',
            'event_type' => 'task.moved', 'actor_id' => '998',
            'payload' => ['subject_id' => 44],
        ]);
        $gone = WebhookEvent::create([
            'delivery_id' => 'evt-2', 'provider' => 'kanban', 'scope_id' => '5',
            'event_type' => 'task.created', 'actor_id' => '999',
            'payload' => ['subject_id' => 43],
        ]);
        $gone->payload = null;
        $gone->save();

        foreach ([$replayable, $replayableTwo, $gone] as $event) {
            AgentDispatch::create([
                'webhook_event_id' => $event->id, 'agent_name' => 'prod-agent', 'error_message' => 'boom',
            ]);
        }

        $this->assertSame(0, Artisan::call('bridge:stats'));
        $out = Artisan::output();

        ConsoleTable::assertRow($out, 'errored (replayable)', '2');
        ConsoleTable::assertRow($out, 'errored (NOT replayable — event payload nulled by retention)', '1');
    }

    public function test_replay_force_reruns_succeeded_dispatch(): void
    {
        $this->writeAgent();
        $event = $this->event();
        $done = AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => 'prod-agent', 'processed_at' => now()->subDay(),
        ]);
        $originalProcessedAt = $done->processed_at;

        $this->artisan('bridge:replay', ['id' => $event->id, '--force' => true])->assertExitCode(0);

        // --force cleared processed_at, so it re-ran and got a fresh timestamp.
        $this->assertTrue($done->fresh()->processed_at->greaterThan($originalProcessedAt));
    }

    public function test_inbox_surfaces_unseen_then_is_silent(): void
    {
        File::ensureDirectoryExists($this->dir.'/state');
        File::put($this->dir.'/state/inbox.jsonl',
            json_encode(['id' => 'evt-1:prod-agent:0', 'ts' => 1.0, 'kind' => 'new_card', 'summary' => 'card 42'])."\n");

        $this->artisan('bridge:inbox', ['--hook-format' => 'plain'])
            ->expectsOutputToContain('new_card')
            ->assertExitCode(0);

        // Seen advanced → second run surfaces nothing (no new output).
        $this->artisan('bridge:inbox', ['--hook-format' => 'plain'])
            ->doesntExpectOutput()
            ->assertExitCode(0);
    }

    public function test_inbox_agent_flag_filters_shared_inbox_and_isolates_cursor(): void
    {
        File::ensureDirectoryExists($this->dir.'/state');
        File::put($this->dir.'/state/inbox.jsonl',
            json_encode(['id' => 'e:pm:0', 'ts' => 1.0, 'agent' => 'pm', 'kind' => 'new_card', 'summary' => 'pm card'])."\n"
            .json_encode(['id' => 'e:backend:0', 'ts' => 1.0, 'agent' => 'backend', 'kind' => 'new_card', 'summary' => 'backend card'])."\n");

        $this->artisan('bridge:inbox', ['--agent' => 'pm', '--hook-format' => 'plain'])
            ->expectsOutputToContain('pm card')
            ->assertExitCode(0);

        // pm saw ONLY its own line (strict filtering proof) and its cursor is separate.
        $this->assertSame(['e:pm:0'], json_decode((string) File::get($this->dir.'/state/inbox-seen-pm.json'), true));

        // backend's cursor is untouched by pm's mark-seen → backend still surfaces its own.
        $this->artisan('bridge:inbox', ['--agent' => 'backend', '--hook-format' => 'plain'])
            ->expectsOutputToContain('backend card')
            ->assertExitCode(0);
    }

    public function test_inbox_reads_per_agent_file_when_present(): void
    {
        config(['bridge.inbox_layout' => 'per-agent']);
        File::ensureDirectoryExists($this->dir.'/state');
        File::put($this->dir.'/state/inbox-pm.jsonl',
            json_encode(['id' => 'e:pm:0', 'ts' => 1.0, 'agent' => 'pm', 'kind' => 'new_card', 'summary' => 'from per-agent file'])."\n");

        $this->artisan('bridge:inbox', ['--agent' => 'pm', '--hook-format' => 'plain'])
            ->expectsOutputToContain('from per-agent file')
            ->assertExitCode(0);
    }

    public function test_inbox_honors_default_agent_env(): void
    {
        config(['bridge.default_agent' => 'pm']);
        File::ensureDirectoryExists($this->dir.'/state');
        File::put($this->dir.'/state/inbox.jsonl',
            json_encode(['id' => 'e:pm:0', 'ts' => 1.0, 'agent' => 'pm', 'kind' => 'new_card', 'summary' => 'pm card'])."\n");

        // Bare bridge:inbox (no --agent) surfaces the default agent and uses its cursor.
        $this->artisan('bridge:inbox', ['--hook-format' => 'plain'])
            ->expectsOutputToContain('pm card')
            ->assertExitCode(0);
        $this->assertFileExists($this->dir.'/state/inbox-seen-pm.json');
        $this->assertFileDoesNotExist($this->dir.'/state/inbox-seen.json');
    }

    public function test_inbox_no_cursor_advance_leaves_intents_unseen(): void
    {
        File::ensureDirectoryExists($this->dir.'/state');
        File::put($this->dir.'/state/inbox.jsonl',
            json_encode(['id' => 'e:x:0', 'ts' => 1.0, 'kind' => 'new_card', 'summary' => 'card 42'])."\n");

        // Peek without advancing → the next run still surfaces it.
        $this->artisan('bridge:inbox', ['--hook-format' => 'plain', '--no-cursor-advance' => true])
            ->expectsOutputToContain('card 42')
            ->assertExitCode(0);
        $this->assertFileDoesNotExist($this->dir.'/state/inbox-seen.json');

        $this->artisan('bridge:inbox', ['--hook-format' => 'plain'])
            ->expectsOutputToContain('card 42')
            ->assertExitCode(0);
    }

    public function test_stats_agent_flag_scopes_metrics(): void
    {
        $event = $this->event();
        AgentDispatch::create(['webhook_event_id' => $event->id, 'agent_name' => 'pm', 'processed_at' => now()]);
        AgentDispatch::create(['webhook_event_id' => $event->id, 'agent_name' => 'backend', 'error_message' => 'boom']);

        // ⛔ THE SCOPING, not the label. `expectsOutputToContain('[pm]')` matched the row's
        // CAPTION — which the command interpolates from the flag and would print whether or not
        // it filtered anything — so dropping the `where('agent_name', …)` left this green
        // (card#7471). backend's row is the discriminator: it is the ERRORED one, so an
        // unscoped run reads 2/1/1 where a scoped one reads 1/1/0.
        $this->assertSame(0, Artisan::call('bridge:stats', ['--agent' => 'pm']));
        $out = Artisan::output();
        ConsoleTable::assertRow($out, 'webhook_events', '1', 'the event count is deliberately NOT agent-scoped');
        ConsoleTable::assertRow($out, 'agent_dispatches [pm]', '1', "backend's dispatch must not be counted");
        ConsoleTable::assertRow($out, 'processed', '1');
        ConsoleTable::assertRow($out, 'errored (replayable)', '0', "backend's error must not be counted");
    }

    public function test_inbox_build_output_envelope_logic(): void
    {
        $cmd = new InboxCommand;
        $lines = [['id' => 'x', 'kind' => 'new_card', 'summary' => 'hi']];

        $this->assertStringNotContainsString('hookSpecificOutput', $cmd->buildOutput($lines, 'plain', 'SessionStart'));

        $wrapped = $cmd->buildOutput($lines, 'claude-code', 'PreToolUse');
        $this->assertStringContainsString('"hookSpecificOutput"', $wrapped);
        $this->assertStringContainsString('"hookEventName":"PreToolUse"', $wrapped);

        // auto: wrap only for additionalContext-supporting events.
        $this->assertStringContainsString('hookSpecificOutput', $cmd->buildOutput($lines, 'auto', 'SessionStart'));
        $this->assertStringNotContainsString('hookSpecificOutput', $cmd->buildOutput($lines, 'auto', 'Stop'));
        $this->assertStringNotContainsString('hookSpecificOutput', $cmd->buildOutput($lines, 'auto', null));
    }

    public function test_replay_command_constructs_without_resolving_dispatch_service(): void
    {
        // #2054: ReplayCommand must NOT constructor-inject DispatchService — its
        // bind reads every agent YAML and console bootstrap instantiates every
        // command, so injecting it would make one malformed YAML crash EVERY
        // artisan command (incl. bridge:check). Constructing the command must
        // not touch the config / resolve DispatchService.
        config(['bridge.config_dir' => '/nonexistent-'.uniqid()]);

        $cmd = new ReplayCommand;

        $this->assertInstanceOf(ReplayCommand::class, $cmd);
    }

    // --- DL-036: outcome surfaced in inspect + replay reports skipped/gate-dropped ---

    public function test_inspect_shows_the_dispatch_outcome_and_reason(): void
    {
        $event = $this->event();
        AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => 'prod-agent',
            'processed_at' => now(), 'outcome' => AgentDispatch::OUTCOME_DROPPED, 'reason' => 'echo: own write',
        ]);

        // Capture via Artisan::output() — robust for table/warn output that
        // expectsOutputToContain doesn't reliably match.
        $code = Artisan::call('bridge:inspect', ['id' => $event->id]);
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('dropped', $out);            // the outcome column
        $this->assertStringContainsString('echo: own write', $out);    // the reason column
    }

    public function test_replay_reports_skipped_processed_rows_and_counts_gate_drops(): void
    {
        $this->writeAgent();
        $event = $this->event();
        // A gate-dropped row (processed + dropped) — exactly what a replay-after-a-
        // gate-fix wants to re-run, but plain replay skips it (it's marked processed).
        AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => 'prod-agent',
            'processed_at' => now(), 'outcome' => AgentDispatch::OUTCOME_DROPPED, 'reason' => 'echo',
        ]);
        // ⛔ AND A PROCESSED ROW THAT WAS *NOT* DROPPED, which is what makes the two counts
        // different numbers. With only the row above, skipped and gate-dropped are both 1 and
        // the "counts gate drops" half of this test's name could not be measured at all
        // (card#7471) — the bare `'gate-DROPPED'` matched a caption, and any count assertion
        // over a one-row fixture would have been a second reading of the same figure.
        File::copy($this->dir.'/prod-agent.yml', $this->dir.'/other-agent.yml');
        AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => 'other-agent',
            'processed_at' => now(), 'outcome' => AgentDispatch::OUTCOME_DELIVERED,
        ]);
        // Counted in neither: --force, which the line advises, does not run an agent with no subscription.
        AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => 'gone-agent',
            'processed_at' => now(), 'outcome' => AgentDispatch::OUTCOME_DROPPED, 'reason' => 'echo',
        ]);

        $code = Artisan::call('bridge:replay', ['id' => $event->id]);
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('skipping 2 already-processed', $out);
        // The DROPPED subset, not the skipped total: a `$dropped` that lost its outcome filter
        // prints 2 here and the caption alone would not notice.
        $this->assertStringContainsString('1 were gate-DROPPED', $out);
        $this->assertStringContainsString('--force', $out);
    }

    public function test_replay_force_resets_the_full_terminal_tuple_not_just_processed_at(): void
    {
        // A re-run can exit via a non-terminal path that reaches no mark*() stamper, which
        // would otherwise leave the prior pass's outcome next to a now-null processed_at
        // (DL-036). Staging throws here, so the row shows the raw reset.
        $this->writeAgent();
        $event = $this->event();
        AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => 'prod-agent',
            'processed_at' => now(), 'outcome' => AgentDispatch::OUTCOME_DELIVERED,
            'reason' => 'stale reason', 'error_message' => 'stale handler note',
        ]);
        config(['bridge.inbox_layout' => 'bogus']);

        $thrown = null;
        try {
            Artisan::call('bridge:replay', ['id' => $event->id, '--force' => true]);
        } catch (ConfigException $e) {
            $thrown = $e;
        }

        $this->assertStringContainsString('BRIDGE_INBOX_LAYOUT', (string) $thrown?->getMessage());
        $d = AgentDispatch::where('agent_name', 'prod-agent')->firstOrFail();
        $this->assertNull($d->processed_at);
        $this->assertNull($d->outcome);
        $this->assertNull($d->reason);
        $this->assertNull($d->error_message);
    }

    public function test_replay_force_keeps_the_result_of_an_agent_this_run_does_not_reach(): void
    {
        $this->writeAgent();
        $event = $this->event();
        AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => 'gone-agent',
            'processed_at' => now(), 'outcome' => AgentDispatch::OUTCOME_DELIVERED,
        ]);

        $this->assertSame(0, Artisan::call('bridge:replay', ['id' => $event->id, '--force' => true]));

        $this->assertStringContainsString("replayed event {$event->id} for agent prod-agent: delivered", Artisan::output());
        $this->assertSame(AgentDispatch::OUTCOME_DELIVERED, AgentDispatch::where('agent_name', 'gone-agent')->firstOrFail()->outcome);
    }

    public function test_replay_force_runs_the_agent_after_a_failed_one_and_a_plain_replay_then_runs_only_the_failed_one(): void
    {
        $handler = new class implements DurableReaction, Handler
        {
            public int $calls = 0;

            public function handle(ReactionTarget $target, AgentConfig $agent): void
            {
                if (++$this->calls === 1) {
                    throw new \RuntimeException('board down');
                }
            }
        };
        app(HandlerRegistry::class)->register('log_intent', $handler);
        $event = $this->event();
        foreach (['a-agent', 'b-agent'] as $name) {
            File::put($this->dir."/{$name}.yml", "subscriptions:\n  - provider: kanban\n    scopes: [5]\nclassifier:\n  class: ".LogIntentClassifier::class."\n");
            AgentDispatch::create([
                'webhook_event_id' => $event->id, 'agent_name' => $name,
                'processed_at' => now(), 'outcome' => AgentDispatch::OUTCOME_DELIVERED,
            ]);
        }

        $thrown = null;
        try {
            Artisan::call('bridge:replay', ['id' => $event->id, '--force' => true]);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertSame('board down', $thrown?->getMessage());
        $this->assertSame([null, 'delivered'], AgentDispatch::orderBy('agent_name')->pluck('outcome')->all());

        $this->assertSame(0, Artisan::call('bridge:replay', ['id' => $event->id]));
        $this->assertStringNotContainsString('for agent b-agent', Artisan::output());
        $this->assertSame(['delivered', 'delivered'], AgentDispatch::orderBy('agent_name')->pluck('outcome')->all());
    }

    #[DataProvider('unmatchedReplays')]
    public function test_replay_that_reaches_no_agent_fails_and_touches_no_result(?string $agent, string $subscribedScope, string $expected): void
    {
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [{$subscribedScope}]\n");
        $event = $this->event();
        $name = $agent ?? 'prod-agent';
        AgentDispatch::create([
            'webhook_event_id' => $event->id, 'agent_name' => $name,
            'processed_at' => now(), 'outcome' => AgentDispatch::OUTCOME_DELIVERED,
        ]);

        $code = Artisan::call('bridge:replay', ['id' => $event->id, '--agent' => $agent, '--force' => true]);
        $out = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString($expected, $out);
        $this->assertStringNotContainsString('replayed event', $out);
        $this->assertSame(AgentDispatch::OUTCOME_DELIVERED, AgentDispatch::where('agent_name', $name)->firstOrFail()->outcome);
    }

    /** @return array<string, array{?string, string, string}> */
    public static function unmatchedReplays(): array
    {
        return [
            'agent not subscribed' => ['gone-agent', '5', "no agent named 'gone-agent' is subscribed to kanban:5"],
            'no agent subscribed' => [null, '6', 'no agent is subscribed to kanban:5'],
        ];
    }

    public function test_replay_fails_when_a_classifier_throws_and_still_reports_the_agent_that_ran(): void
    {
        $this->writeAgent();
        File::put($this->dir.'/broken-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\nclassifier:\n  class: ".ThrowingClassifier::class."\n");
        $event = $this->event();

        $code = Artisan::call('bridge:replay', ['id' => $event->id]);
        $out = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString("event {$event->id} FAILED for agent broken-agent: errored", $out);
        $this->assertStringContainsString('classifier boom', $out);
        $this->assertStringContainsString("replayed event {$event->id} for agent prod-agent: delivered", $out);
    }

    public function test_replay_does_not_claim_a_replay_when_every_agent_was_already_done(): void
    {
        $this->writeAgent();
        $event = $this->event();
        AgentDispatch::create(['webhook_event_id' => $event->id, 'agent_name' => 'prod-agent', 'processed_at' => now()]);

        $this->assertSame(0, Artisan::call('bridge:replay', ['id' => $event->id]));
        $this->assertStringContainsString('nothing was replayed', Artisan::output());
    }

    /**
     * card#10869 — THE RELEASE PROPERTY, at the command level: an install whose roster seat has no
     * `kanban_user_id` must be told so by name and must still EXIT 0 (operator ruling C: WARN
     * until the roster carries the ids; the flip to fail is not built). A unit test pins
     * the severity; this pins that the severity is the one that leaves the exit code alone.
     */
    public function test_check_warns_on_a_roster_seat_with_no_kanban_user_id_and_still_exits_zero(): void
    {
        // card#11172 / DL-450: an agent that takes no cards and whose roster seat has no id is
        // WARNED (its events are not attributed to it) and the exit code does not move; a
        // board-tools agent in the same state FAILS, which AgentKanbanUserRosterCheckTest pins.
        File::put($this->dir.'/impl.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n");
        $coord = $this->dir.'/coordination.config.json';
        File::put($coord, (string) json_encode(['project' => 'p', 'roster' => [['name' => 'impl', 'role' => 'impl']]]));
        config([
            'bridge.coord_config_path' => $coord,
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertStringContainsString("WARN: agent impl: its coord roster seat 'impl' carries no kanban user id for this kanban instance ('kanban.example.com')", $out);
        $this->assertStringContainsString('kanban events are not attributed to it', $out);
        $this->assertSame(0, $code);
    }

    public function test_check_surfaces_an_id_collision_on_the_console(): void
    {
        // Two agents sharing a kanban_user_id silently bypasses attribution (DL-007
        // warn). bridge:check must surface it to the operator console, not only to
        // the log where it goes unnoticed. Warn-level (exit 0), not a failure.
        // Since DL-450 the id is each agent's roster seat's: two seats the roster gives one id.
        $yaml = "subscriptions:\n  - provider: kanban\n    scopes: [5]\n";
        File::put($this->dir.'/agent-a.yml', $yaml);
        File::put($this->dir.'/agent-b.yml', $yaml);
        $this->seat('agent-a', 500);
        $this->seat('agent-b', 500);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('shared by multiple agents', $out);
    }

    public function test_check_surfaces_a_coordination_agent_claiming_a_github_account_on_the_console(): void
    {
        // card#9152 / DL-373. The composition, not the check: the leg reads
        // `CheckContext::$configs` and `CheckContext::$registry`, both of which the command
        // publishes AFTER its per-agent loop — a leg registered one slot earlier would see
        // an empty roster and report a clean install forever. Warn-level, so the exit code
        // does not move.
        File::put($this->dir.'/me.yml',
            "identity:\n  github_user_id: 12000042\n"
            ."subscriptions:\n  - provider: github\n    scopes: ['org/coord']\n"
            ."classifier:\n  class: '".CoordinationClassifier::class."'\n");

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('agent me: identity.github_user_id = 12000042', $out);
        $this->assertStringContainsString('THIS SEAT IS DEAF', $out);
    }

    public function test_check_warns_when_channel_socket_parent_dir_is_missing(): void
    {
        // DL-039: a channel.socket whose parent dir doesn't exist makes live-wake
        // silently no-op — classically a uid mismatch after a host restore. bridge:
        // check must surface it at preflight (warn, not fail — the socket itself is
        // the channel server's to create).
        File::put($this->dir.'/prod-agent.yml',
            "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."channel:\n  socket: /run/user/999999/nonexistent-dir/x.sock\n");

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('channel.socket parent dir', $out);
        $this->assertStringContainsString('does not exist', $out);
    }

    private function writeAgentWithChannelSocket(string $socket): void
    {
        File::put($this->dir.'/prod-agent.yml',
            "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."channel:\n  socket: {$socket}\n");
    }

    public function test_check_surfaces_channel_bind_failure_marker(): void
    {
        // FR #2444: a session whose connector lost the bind race leaves a visible
        // .FAILED marker (the swallowed stderr never showed it). bridge:check
        // surfaces it loudly (warn, not fail).
        $sock = $this->dir.'/x.sock';
        // The connector's own body shape as of channel-server 0.9.13 (card#8984): it
        // ENUMERATES the causes rather than naming one. A pre-0.9.13 seat still writes the
        // old "another session holds the channel" body — which is why `bridge:check`'s own
        // tail points at the doc instead of summarising whatever is in the file.
        File::put($sock.'.FAILED', "2026-06-12T00:00:00Z pid=1 prod-agent: EADDRINUSE binding unix:{$sock} — not bindable. Causes include: (1) this session's previous channel server after re-provisioning (/mcp reconnect does not stop the previous channel server — restart the session); (2) another Claude Code session or another process holding it (close it, or set BRIDGE_CHANNEL_PORT / BRIDGE_CHANNEL_SOCKET); (3) [unix only] a leaked socket file — or any other file — occupying the path, with no listener (rm it only if you are sure no server is running). THIS Claude Code session is deaf to live-wake until then.\n");
        $this->writeAgentWithChannelSocket($sock);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('bind-FAILURE marker', $out);
    }

    /**
     * THE LISTENER IS BOUND IN THIS PROCESS AND HELD OPEN ACROSS THE WHOLE RUN, so its
     * lifetime is this method's control flow rather than a wall clock the `bridge:check`
     * below has to beat (card#7209). The previous shape forked a child that held the bind
     * for a hardcoded 3-second `stream_socket_accept()` window while the parent ran an
     * unbounded check inside it — so a parent that took longer than the window probed a
     * socket whose listener had already gone, the check CORRECTLY reported it dead, and
     * the assertion red on a race the test did not control. Widening the child's window
     * only moves that boundary; the parent was the unbounded half.
     *
     * NO FORK IS NEEDED, for the reason the HTTP twin below states: a bound listening
     * socket completes the connect handshake from the kernel's backlog with no
     * `accept()` at all, and the probe only connects and closes. That property is
     * asserted against a real host by
     * `SystemChannelProbeEnvironmentTest::test_a_live_unix_socket_answers_connected_with_no_error`.
     * Dropping the fork also drops the `pcntl` skip (this leg now runs everywhere) and
     * with it the shutdown-over-fork hazard the child's `SIGKILL` existed to dodge — a
     * graceful child exit sent COM_QUIT on the fork-inherited DB connection, surfacing in
     * the PARENT as "MySQL server has gone away" under a real MariaDB driver.
     */
    public function test_check_reports_channel_socket_live_when_a_process_accepts_the_connection(): void
    {
        $sock = $this->dir.'/live.sock';
        $server = @stream_socket_server('unix://'.$sock, $errno, $errstr);
        $this->assertNotFalse($server, "could not bind unix://{$sock}: {$errstr}");
        $this->writeAgentWithChannelSocket($sock);

        try {
            $code = Artisan::call('bridge:check');
            $out = Artisan::output();
        } finally {
            fclose($server);
        }

        $this->assertSame(0, $code);
        $this->assertStringContainsString('channel socket live', $out);
    }

    private function writeAgentWithChannelUrl(string $url): void
    {
        File::put($this->dir.'/prod-agent.yml',
            "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            ."channel:\n  url: {$url}\n");
    }

    public function test_check_reports_channel_http_endpoint_live_when_listener_present(): void
    {
        // FR-2: on an HTTP-transport agent (channel.url, no socket) the liveness
        // signal is a TCP connect to the loopback/tunnel port — not a UDS probe.
        // A bound, listening TCP socket completes the connect handshake even
        // without accept(), so no fork is needed.
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, 'could not bind a TCP listener');
        $port = (int) explode(':', (string) stream_socket_get_name($server, false))[1];
        $this->writeAgentWithChannelUrl("http://127.0.0.1:{$port}/");

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        fclose($server);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('channel HTTP endpoint live', $out);
    }

    public function test_check_warns_when_channel_http_endpoint_not_answering(): void
    {
        // Bind then close to get a port that is free at probe time.
        $tmp = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($tmp);
        $port = (int) explode(':', (string) stream_socket_get_name($tmp, false))[1];
        fclose($tmp);
        $this->writeAgentWithChannelUrl("http://127.0.0.1:{$port}/");

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('not answering', $out);
    }

    public function test_check_surfaces_http_channel_bind_failure_marker(): void
    {
        // The HTTP marker the server writes is $XDG_RUNTIME_DIR (or os.tmpdir())
        // /agent-webhook-bridge-channel-<name>.http-<port>.FAILED. bridge:check
        // surfaces it best-effort when run on the agent host. Pin XDG to the temp
        // dir so the test controls the base, and restore it after.
        $prevXdg = getenv('XDG_RUNTIME_DIR');
        putenv('XDG_RUNTIME_DIR='.$this->dir);
        try {
            $port = 8790;
            File::put($this->dir."/agent-webhook-bridge-channel-prod-agent.http-{$port}.FAILED",
                "2026-06-13T00:00:00Z pid=1 prod-agent: EADDRINUSE binding http://127.0.0.1:{$port} — not bindable. Causes include: (1) this session's previous channel server after re-provisioning (/mcp reconnect does not stop the previous channel server — restart the session); (2) another Claude Code session or another process holding it (close it, or set BRIDGE_CHANNEL_PORT / BRIDGE_CHANNEL_SOCKET); (3) [unix only] a leaked socket file — or any other file — occupying the path, with no listener (rm it only if you are sure no server is running). THIS Claude Code session is deaf to live-wake until then.\n");
            $this->writeAgentWithChannelUrl("http://127.0.0.1:{$port}/");

            $code = Artisan::call('bridge:check');
            $out = Artisan::output();
            $this->assertSame(0, $code);
            $this->assertStringContainsString('bind-FAILURE marker', $out);
        } finally {
            $prevXdg === false ? putenv('XDG_RUNTIME_DIR') : putenv('XDG_RUNTIME_DIR='.$prevXdg);
        }
    }

    public function test_check_warns_when_channel_socket_is_stale_with_no_listener(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl required for the UDS stale-socket listener');
        }
        $sock = $this->dir.'/stale.sock';
        $pid = pcntl_fork();
        if ($pid === 0) {
            $server = @stream_socket_server('unix://'.$sock, $errno, $errstr);
            if ($server !== false) {
                sleep(30); // hold the bind; the parent SIGKILLs us mid-sleep
            }
            // Hard-exit (see the liveness test) so the failure path can't COM_QUIT
            // the fork-inherited DB connection either.
            posix_kill(posix_getpid(), SIGKILL);
        }
        $deadline = microtime(true) + 3.0;
        while (! file_exists($sock) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        // Kill the listener: the UDS inode persists on disk but nothing listens now.
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
        clearstatcache();
        $this->assertFileExists($sock);
        $this->writeAgentWithChannelSocket($sock);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('nothing is listening', $out);
    }

    // ---- channel-server SNAPSHOT legs (DL-229, card 5108) -------------------
    // bridge:check certified the running socket but never the DEPLOYED files the
    // next session respawns from.

    /**
     * An agent with NO `channel:` block — the only configuration that reaches zero
     * `unvalidated` findings since DL-237. `ChannelSnapshotProbe` is invoked only for
     * an agent with a channel socket, url or server_path, so this one never enters it:
     * an undeclared server_path reports `unvalidated` (DL-229/DL-236) and a declared
     * one now reports the launch disclosure (DL-237).
     */
    private function writeAgentWithoutChannel(): void
    {
        File::put($this->dir.'/prod-agent.yml',
            "subscriptions:\n  - provider: kanban\n    scopes: [5]\n");
    }

    private function writeAgentWithChannelServerPath(?string $serverPath): void
    {
        $block = "channel:\n  socket: {$this->dir}/snap.sock\n";
        if ($serverPath !== null) {
            $block .= "  server_path: {$serverPath}\n";
        }
        File::put($this->dir.'/prod-agent.yml',
            "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
            .$block);
    }

    /**
     * A healthy deployed snapshot at $version: the entry file, a manifest, the
     * sibling module, and installed dependencies. Pass $omit to drop one of the
     * relative paths, $withNodeModules: false for the never-ran-npm-ci case.
     *
     * @param  list<string>  $omit
     */
    private function deploySnapshot(string $dir, string $version, array $omit = [], bool $withNodeModules = true): string
    {
        File::ensureDirectoryExists($dir);
        $files = [
            'package.json' => (string) json_encode(['name' => 'snap', 'version' => $version]),
            ChannelSnapshotProbe::ENTRY_FILE => "import http from 'node:http';\nimport { deriveMeta } from './channel-lib.mjs';\n",
            'channel-lib.mjs' => "export const deriveMeta = () => ({});\n",
        ];
        foreach ($files as $relative => $contents) {
            if (in_array($relative, $omit, true)) {
                continue;
            }
            File::put($dir.'/'.$relative, $contents);
        }
        if ($withNodeModules) {
            File::ensureDirectoryExists($dir.'/node_modules');
        }

        return $dir;
    }

    public function test_check_reports_an_undeclared_channel_server_path_as_unvalidated(): void
    {
        // Absent ⇒ severity `unvalidated`, never silently and never a fail: the
        // bridge cannot infer the path (it may run as a different OS user and cannot
        // read the agent's .mcp.json), so an undeclared seat is unvalidated, not
        // broken — and "notice" is the name DL-236 (c) rejects, so it is not used
        // for this behavior anywhere, including in the name of its own test.
        $this->writeAgentWithChannelServerPath(null);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('channel.server_path not declared', $out);
        $this->assertStringContainsString('snapshot not validated', $out);
        // card 5170: and the run DISCLOSES it in aggregate. Without the tally the
        // only trace of a check that never ran is one line among dozens, and a
        // zero exit reads as "everything validated".
        $this->assertStringContainsString('1 finding(s) reported `unvalidated`', $out);
        $this->assertStringContainsString('this run says nothing about what they would have found', $out);
        // And it does not over-claim — the assertion that has moved TWICE with the
        // disclosure it guards. It first said the count was a FLOOR because a leg that
        // could not measure usually reported `warn`; DL-251 swept those, so that
        // sentence became false and the line was narrowed rather than deleted (deleting
        // it would read as "everything unmeasured is now counted", which the sweep does
        // not earn). What survives is the residual the rule cannot reach: it is keyed on
        // what a leg CONCLUDED (card#5291).
        $this->assertStringContainsString('legs that REPORTED being unable to measure', $out);
        $this->assertStringContainsString('is not counted here', $out);
        // THE RESIDUAL IS NOT DESCRIBED AS SILENCE, and this asserts the correction rather
        // than the wording it replaced. "a leg that failed to notice … still says nothing"
        // was false — such a leg can also report the conclusion it would have drawn
        // (card#5698) — and telling an operator the residual is silent implies everything
        // they DO see is precise.
        $this->assertStringContainsString('it may say nothing, or say what it would have concluded', $out);
        // "the disclosed population" is gone for a second reason: `emitInventory()` prints
        // one line above this and discloses the NOT-RUN checks, which this count excludes.
        $this->assertStringNotContainsString('the disclosed population', $out);
        // The claim it must NOT make: the old floor-because-of-`warn` wording is gone
        // BECAUSE the sweep landed, so its survival would mean the sweep did not.
        $this->assertStringNotContainsString('This count is a floor', $out);
        // DL-242 STAGE 8 MOVED THE SECOND HALF OF THIS GUARANTEE TO A STRONGER
        // MECHANISM, and this asserts the mechanism rather than dropping the
        // guarantee. The old wording had to add "no tally line does NOT mean every
        // leg ran", because a missing tally was the operator's ONLY signal and it
        // could not speak for a check that never ran. The inventory line now always
        // prints and accounts for every registered check, so that caveat is
        // answered by data instead of prose — and the tally is left saying only the
        // one thing it still says. DL-251 narrowed it AGAIN — the `warn` sites are swept, so
        // what survives is that the rule is keyed on what a leg CONCLUDED (card#5291).
        // ⛔⚑ THE PROPERTY, NOT THE FIGURE — card#9150 and card#9152 made this same removal
        // independently on their own branches, and this is the composition of both rather than
        // either one taken whole. The assertion carried the literal `41`: a THIRD copy of the
        // registered total, beside the id list in `Tests\Unit\Console\CheckCommandRegistrationTest`
        // and the deliberate second statement in `Tests\Feature\Console\Check\CheckGoldenTest`.
        // A third copy states nothing those two do not, and unlike them it was incidental to
        // what this test is ABOUT — that the inventory line prints at all, and that its head and
        // its tail name the same number — so it bought a red here every time a leg was
        // registered. That property is what is asserted now, off ONE match, and a check added
        // or removed no longer reds this test for a reason it was never asserting.
        $this->assertSame(
            1,
            preg_match('/^checks: (\d+) registered · .*\. All (\d+) are accounted for/m', $out, $inv),
            'the run printed no inventory line — every run must state what it covered',
        );
        $this->assertSame($inv[1], $inv[2], 'the inventory line\'s trailing total disagrees with its own registered count');
    }

    public function test_check_prints_no_unvalidated_tally_when_nothing_reported_unvalidated(): void
    {
        // card 5170: SILENT at zero, not "0 unvalidated". The tally is a
        // disclosure about checks that did not run; an install with none has
        // nothing to disclose, and a permanent zero line is noise operators learn
        // to skip past — which is how the next non-zero one gets missed.
        //
        // RENAMED from `…_when_every_leg_ran`, and the fixture changed with it
        // (DL-237). It used to declare a healthy far-future `server_path`; every such
        // agent now reports the launch disclosure, so that fixture can no longer
        // produce zero. An agent with no `channel:` block at all never enters the
        // snapshot probe, which is the honest zero — and the old name was about to
        // become false either way, since no leg anywhere measures the launch.
        $this->writeAgentWithoutChannel();

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        // POSITIVE CONTROL: asserting the ABSENCE of a tally proves nothing unless the
        // command actually ran and produced output for this agent — otherwise a config
        // that fails to load reads as "silent at zero".
        $this->assertStringContainsString('agent config ok: prod-agent', $out);
        $this->assertStringNotContainsString('unvalidated', $out);
        $this->assertStringNotContainsString('finding(s) reported', $out);
    }

    public function test_the_unvalidated_tally_does_not_accumulate_across_invocations(): void
    {
        // The console command is resolved from the container, so a second
        // Artisan::call in the same process can reuse THIS instance — an
        // unreset counter would report 2 for one undeclared agent, and the
        // green-vs-never-looked signal the tally exists to give would be a
        // number nobody can trust.
        $this->writeAgentWithChannelServerPath(null);

        Artisan::call('bridge:check');
        Artisan::output();
        $code = Artisan::call('bridge:check');
        $second = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('1 finding(s) reported `unvalidated`', $second);
        $this->assertStringNotContainsString('2 finding(s) reported', $second);
    }

    public function test_check_fails_on_a_dangling_channel_server_path(): void
    {
        // Branch 1 — existence BEFORE classification. A dangling symlink resolves
        // non-strictly to a stale path that differs from the checkout; classifying
        // first would version-compare against a directory that is not there.
        $target = $this->dir.'/removed-deployment';
        $link = $this->dir.'/channel-server';
        File::ensureDirectoryExists($target);
        symlink($target, $link);
        File::deleteDirectory($target);
        $this->writeAgentWithChannelServerPath($link);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('channel server path does not resolve', $out);
        $this->assertStringContainsString('repoint the symlink', $out);
        // Each FAIL message is distinct — same severity, different operator action;
        // merging them hands out the wrong instruction half the time.
        $this->assertStringNotContainsString('dependencies are not installed', $out);
        $this->assertStringNotContainsString('names a file', $out);
    }

    public function test_check_fails_when_the_deployment_has_no_node_modules(): void
    {
        // The half-completed re-sync: `cp -R` done, `npm ci` never run. Node then
        // dies on ERR_MODULE_NOT_FOUND for the MCP SDK at the next session start,
        // and nothing else in bridge:check sees it. A distinct FAIL because it is a
        // distinct operator action.
        $deployed = $this->deploySnapshot($this->dir.'/deployed', '99.0.0', withNodeModules: false);
        $this->writeAgentWithChannelServerPath($deployed);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('dependencies are not installed', $out);
        $this->assertStringContainsString('not installed at '.$deployed, $out);
        $this->assertStringContainsString('fix: run `npm ci` in that directory', $out);
        // Distinct from the other FAILs, and it must NOT certify the deployment.
        $this->assertStringNotContainsString('does not exist', $out);
        $this->assertStringNotContainsString('repoint the symlink', $out);
        $this->assertStringNotContainsString('has its entry file and node_modules', $out);
    }

    public function test_check_does_not_claim_the_entry_loads(): void
    {
        // A healthy snapshot is certified only for what was actually tested: no node
        // was executed, so "loads" is a claim this probe cannot make — and the one
        // it used to make while node died on a missing bare dependency.
        $deployed = $this->deploySnapshot($this->dir.'/deployed', '99.0.0');
        $this->writeAgentWithChannelServerPath($deployed);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('has its entry file and node_modules', $out);
        $this->assertStringContainsString('a presence check, not a load test', $out);
        // ⛔ WORD-BOUNDARED, and not a style preference. The claim this guards is the
        // check saying the entry "loads"; a BARE substring search answers about the
        // letters, not the claim, and `payloads` contains them — so DL-315's retention
        // posture line (`null payloads >7d`) reddened this test while making no claim
        // about the entry at all. `uploads`, `downloads` and `reloads` are the same
        // trap waiting. \bloads\b does not match inside `payloads` (no boundary
        // between `y` and `l`), so it still catches the sentence it exists to catch.
        $this->assertDoesNotMatchRegularExpression('/\bloads\b/', $out);
    }

    public function test_check_reports_a_server_path_that_names_a_file_as_a_file(): void
    {
        // The path resolves fine — it just is not a directory. AgentConfig
        // normalizes only the `.mjs` entry suffix, so an operator pointing at
        // `server.js` or a wrapper lands here and used to be told to "repoint the
        // symlink" for a path with no symlink in it.
        $wrapper = $this->dir.'/launch-channel.js';
        File::put($wrapper, "require('./real');\n");
        $this->writeAgentWithChannelServerPath($wrapper);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('names a file, not the channel-server directory', $out);
        $this->assertStringContainsString("fix: set channel.server_path in the agent's YAML to the deployed DIRECTORY", $out);
        $this->assertStringNotContainsString('repoint the symlink', $out);
        $this->assertStringNotContainsString('does not resolve', $out);
    }

    public function test_check_warns_when_the_deployed_snapshot_is_stale(): void
    {
        // Branch 3 — a real snapshot (resolves outside the checkout) ⇒ both legs.
        // WARN, not fail: a stale copy still launches, it just lacks newer fixes.
        $deployed = $this->deploySnapshot($this->dir.'/deployed', '0.0.1');
        $this->writeAgentWithChannelServerPath($deployed);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('is STALE (deployed 0.0.1 < bundled', $out);
        $this->assertStringContainsString('npm ci', $out);
        // The one-time cure AND the permanent one: a symlinked deployment resolves
        // into the checkout, so the version compare becomes a self-compare and the
        // whole staleness class stops recurring. Named here because a re-copy fixes
        // this instance and leaves the next one to happen.
        $this->assertStringContainsString('deploy as a SYMLINK to '.base_path('examples/channel-servers'), $out);
        $this->assertStringContainsString('has its entry file and node_modules', $out);
        // The launch disclosure rides on the STALE branch too (DL-237): re-copying
        // fixes drift and still tells this operator nothing about whether the result
        // launches. Not the DL-229 (h) shape — (h) rejects two findings pointing at
        // one action, and these point at two (re-copy; then assert on the seat).
        $this->assertSame(1, substr_count($out, 'was NOT launch-tested'));
    }

    public function test_check_accepts_a_current_snapshot_and_takes_the_entry_mjs_form(): void
    {
        // A far-future version is "current" whatever the bundled one is, so the
        // assertion doesn't drift with every channel-server bump. server_path is
        // given as the ENTRY .mjs — normalized to its directory at load.
        $deployed = $this->deploySnapshot($this->dir.'/deployed', '99.0.0');
        $this->writeAgentWithChannelServerPath($deployed.'/agent-webhook-bridge-channel.mjs');

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('is current (deployed 99.0.0 >= bundled', $out);
    }

    public function test_check_names_absence_when_the_deployed_package_json_is_missing(): void
    {
        // The version leg never crashes on it: a manifest that is not there is one
        // of the four causes, and the only one the destructive re-copy answers.
        // WARN, not FAIL — the entry file and node_modules are both present, so the
        // MCP server still launches; we just cannot say whether it is current.
        $deployed = $this->deploySnapshot($this->dir.'/deployed', '0.8.0', omit: ['package.json']);
        $this->writeAgentWithChannelServerPath($deployed);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('package.json is not present', $out);
        $this->assertStringContainsString('cannot tell whether the deployed copy is stale', $out);
        $this->assertStringContainsString('re-copy the WHOLE directory as the OS user who owns it (`cp -R ', $out);
    }

    public function test_check_omits_destructive_advice_when_package_json_is_unreadable(): void
    {
        // SPLIT FROM THE ABOVE (canon #7): "missing or unreadable … cp -R" was false
        // here (the file is right there) and its advice was wrong — a copy lands
        // with the same ownership problem while overwriting the entry file and every
        // other local edit on its way past. The directory stays traversable, so the
        // hoisted visibility gate passes and this is genuinely a per-FILE read
        // failure, not an invisible path.
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root reads a 0000 file');
        }
        $deployed = $this->deploySnapshot($this->dir.'/deployed', '0.8.0');
        chmod($deployed.'/package.json', 0000);
        $this->writeAgentWithChannelServerPath($deployed);

        try {
            $code = Artisan::call('bridge:check');
            $out = Artisan::output();
        } finally {
            chmod($deployed.'/package.json', 0644);
        }

        $this->assertSame(0, $code);   // warn, never a fail
        // card#9121: the sentence stopped naming permissions as the cause when the read
        // moved onto the guarded reader — a permission denial is one of several refusals
        // that reach this status, and the status establishes only that something is at the
        // path and this run did not read it. The 0000 file below is still that case.
        $this->assertStringContainsString('package.json exists but was NOT read by this process', $out);
        $this->assertStringNotContainsString('is not present', $out);
        $this->assertStringNotContainsString('cp -R', $out);
    }

    public function test_check_names_malformation_when_package_json_does_not_parse(): void
    {
        // The fourth cause, and the third one "missing or unreadable" misreported.
        // A corrupt manifest does not need a whole directory replaced.
        $deployed = $this->deploySnapshot($this->dir.'/deployed', '0.8.0');
        File::put($deployed.'/package.json', "{ not json at all\n");
        $this->writeAgentWithChannelServerPath($deployed);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('package.json does not parse as a JSON object', $out);
        $this->assertStringContainsString('repair the manifest', $out);
        $this->assertStringNotContainsString('is not present', $out);
        $this->assertStringNotContainsString('cp -R', $out);
    }

    public function test_check_skips_the_version_leg_for_a_repo_direct_server_path(): void
    {
        // Branch 2 — classified on the RESOLVED REALPATH. The symlinked topology
        // (~/agent-webhook-bridge-channel → <checkout>/examples/channel-servers)
        // LOOKS external but resolves internal: the snapshot IS the checkout, so a
        // version compare would be a meaningless self-compare.
        //
        // The checkout is a copy under this test's own directory, because the dependency
        // leg applies here too (an agent launched straight out of the checkout needs
        // node_modules as much as a copied snapshot does) and a node_modules planted in
        // the real tree would be seen by the other processes of a parallel run.
        $checkout = $this->dir.'/checkout';
        $this->copyOfTheReference($checkout.'/examples/channel-servers');
        foreach (['vendor', 'resources', 'VERSION'] as $readOnly) {
            symlink(base_path($readOnly), $checkout.'/'.$readOnly);
        }
        $link = $this->dir.'/channel-server';
        symlink($checkout.'/examples/channel-servers', $link);
        $this->writeAgentWithChannelServerPath($link);

        $this->app->setBasePath($checkout);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertStringContainsString("IS this checkout's examples/channel-servers", $out);
        $this->assertStringContainsString('version compare skipped', $out);
        $this->assertStringNotContainsString('is current (deployed', $out);
        $this->assertStringNotContainsString('is STALE (deployed', $out);
        // The presence leg still runs on the repo-direct copy and needs NO special
        // case for it — asserted rather than reasoned about, since the repo-direct
        // symlink is the topology the reference README recommends.
        $this->assertStringContainsString('has its entry file and node_modules', $out);
        // …and so does the launch disclosure (DL-237). THIS is the case that decided
        // the placement: emitting it on the version-EQUAL branch alone left the
        // RECOMMENDED topology with a fully green run and no disclosure at all —
        // "green check, dark seat" reintroduced by the fix for it.
        $this->assertStringContainsString('was NOT launch-tested', $out);
        $this->assertSame(1, substr_count($out, 'was NOT launch-tested'));
        $this->assertStringContainsString('1 finding(s) reported `unvalidated`', $out);
    }

    public function test_check_reports_unvalidated_rather_than_fails_when_the_path_is_invisible_to_this_user(): void
    {
        // A path we cannot SEE is not a path that is gone: an ancestor denying
        // traversal makes is_dir() false exactly as a removed directory does, and the
        // bridge routinely runs as a DIFFERENT OS user than the agent (DL-227's
        // same-box topology). Asserting the fatal there would be the confident wrong
        // answer this whole check exists to avoid.
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root bypasses directory permission checks');
        }
        $outer = $this->dir.'/private-home';
        $deployed = $this->deploySnapshot($outer.'/channel-servers', '0.8.0');
        chmod($outer, 0000);
        $this->writeAgentWithChannelServerPath($deployed);

        try {
            $code = Artisan::call('bridge:check');
            $out = Artisan::output();
        } finally {
            chmod($outer, 0755);   // or tearDown cannot delete the tree
        }

        $this->assertSame(0, $code);   // NOT a fail — we could not conclude
        $this->assertStringContainsString('is not visible to this user', $out);
        $this->assertStringContainsString('could NOT be validated', $out);
        $this->assertStringNotContainsString('does not resolve', $out);
    }

    public function test_check_reports_unvalidated_rather_than_fails_when_the_deployed_directory_itself_denies_traversal(): void
    {
        // The SIBLING of the test above, and the topology DL-227 is actually built
        // around: the deployment directory ITSELF is 0700 to the bridge's user.
        // Statting a directory needs +x on its PARENT, not on itself, so is_dir()
        // returns TRUE here and the existence branch is skipped entirely — every
        // downstream stat (package.json, the entry file) then hits the same
        // EACCES/ENOENT ambiguity with no guard, and a healthy, current deployment
        // was reported as "does not point at a channel-server deployment" with
        // `cp -R` remediation that would overwrite it.
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root bypasses directory permission checks');
        }
        $deployed = $this->deploySnapshot($this->dir.'/deployed', '99.0.0');
        chmod($deployed, 0000);
        $this->writeAgentWithChannelServerPath($deployed);

        try {
            $this->assertTrue(is_dir($deployed), 'the premise: the leaf denies traversal but still stats as a directory');
            $code = Artisan::call('bridge:check');
            $out = Artisan::output();
        } finally {
            chmod($deployed, 0755);   // or tearDown cannot delete the tree
        }

        $this->assertSame(0, $code);   // NOT a fail — we could not conclude
        $this->assertStringContainsString('is not visible to this user', $out);
        $this->assertStringContainsString('could NOT be validated', $out);
        $this->assertStringNotContainsString('does not point at a channel-server deployment', $out);
        $this->assertStringNotContainsString('cp -R', $out);
        $this->assertStringNotContainsString('dependencies are not installed', $out);
        // ONE warn, naming the DIRECTORY that needs +x. Guarding per-stat instead
        // emitted this twice and named a FILE (…/package.json, then …/-channel.mjs)
        // as the "channel server path" — sending the operator to chmod a file.
        $this->assertStringContainsString("channel server path {$deployed} is not visible", $out);
        $this->assertSame(1, substr_count($out, 'is not visible to this user'));
        $this->assertStringNotContainsString('package.json is not visible', $out);
        $this->assertStringNotContainsString(ChannelSnapshotProbe::ENTRY_FILE.' is not visible', $out);
    }

    public function test_check_fails_when_channel_server_path_is_not_a_deployment(): void
    {
        // A resolvable directory with no entry file in it — `server_path` points at
        // the wrong place, and there is nothing for the MCP client to launch.
        // Without this single existence test an EMPTY directory certifies clean.
        // Distinct from the dangling message: a different operator action.
        File::ensureDirectoryExists($this->dir.'/empty');
        $this->writeAgentWithChannelServerPath($this->dir.'/empty');

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('does not point at a channel-server deployment', $out);
        $this->assertStringContainsString("fix: set channel.server_path to the directory the seat's .mcp.json starts the channel server from", $out);
        $this->assertStringNotContainsString('repoint the symlink', $out);
        $this->assertStringNotContainsString('has its entry file and node_modules', $out);
    }

    // ---- the retired completeness leg (DL-237) ------------------------------
    // DL-230 caught its motivating incident by ENUMERATING the reference file set.
    // A launch catches the same incident and is more precise in both directions —
    // but a launch run from the BRIDGE's OS user proves the entry loads for the
    // bridge's user, not the agent's, so `bridge:check` must NOT execute node. What
    // it does instead is DISCLOSE that the question went unmeasured. These run
    // through the REAL command against the REAL checkout reference.

    /**
     * A whole-directory copy of this checkout's `examples/channel-servers`, minus
     * $omit, plus the `node_modules` a prior `npm ci` left behind — so the fixture
     * stays version-EQUAL with the checkout across every channel-server bump, which
     * is the branch under test.
     *
     * @param  list<string>  $omit
     */
    private function copyOfTheReference(string $dir, array $omit = []): string
    {
        $reference = base_path('examples/channel-servers');
        $walk = function (string $from, string $prefix) use (&$walk, $dir, $omit): void {
            foreach (array_diff((array) scandir($from), ['.', '..', 'node_modules']) as $entry) {
                $path = $from.'/'.$entry;
                $relative = $prefix.$entry;
                if (is_dir($path)) {
                    $walk($path, $relative.'/');

                    continue;
                }
                if (! in_array($relative, $omit, true)) {
                    File::ensureDirectoryExists(dirname($dir.'/'.$relative));
                    File::copy($path, $dir.'/'.$relative);
                }
            }
        };
        File::ensureDirectoryExists($dir);
        $walk($reference, '');
        File::ensureDirectoryExists($dir.'/node_modules');

        return $dir;
    }

    public function test_check_does_not_fail_a_version_matched_snapshot_missing_a_reference_file(): void
    {
        // THE POPULATION THAT RETIRES THE LEG, through the real command. This copy is
        // missing `channel-lib.mjs` — the DL-230 incident — and `bridge:check` now
        // exits 0 on it. That is deliberate and it is NOT a regression to a silent
        // green: the run says outright that the launch was not measured, and names
        // the seat-side check that measures it. Enumerating files here bought a FAIL
        // on this deployment at the cost of a FAIL on a pruned-but-working one, and
        // still never actually launched anything.
        $deployed = $this->copyOfTheReference($this->dir.'/deployed', omit: ['channel-lib.mjs']);
        $this->writeAgentWithChannelServerPath($deployed);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringNotContainsString('is MISSING', $out);
        $this->assertStringContainsString('was NOT launch-tested', $out);
        // The finding's own lines: its first line and the indented fix and detail under it.
        $this->assertSame(1, preg_match('/^UNVALIDATED: .*was NOT launch-tested.*(?:\n  .*)*/m', $out, $block));
        $disclosure = $block[0];
        $this->assertRemedyIsADeclaredSeatTool($disclosure);
        $this->assertStringContainsString('docs/seat-tools.md', $disclosure);
        $this->assertStringContainsString('ON THAT SEAT', $out);
        // EXACTLY one per agent, never one per leg — it is a statement about the run.
        $this->assertSame(1, substr_count($out, 'was NOT launch-tested'));
        // …and the disclosure reaches the closing tally, so a zero exit is not read
        // as "the snapshot was certified" (DL-236).
        $this->assertStringContainsString('1 finding(s) reported `unvalidated`', $out);
    }

    public function test_check_still_exits_0_when_the_launch_disclosure_is_the_only_unvalidated_finding(): void
    {
        // The exit contract, asserted end to end rather than inferred from
        // `emitFinding()`'s return type: `unvalidated` renders, counts, and NEVER
        // flips the exit. A version-matched deployment is the population that would
        // have been broken by getting this wrong, since every install with a
        // co-located current snapshot now emits one.
        $deployed = $this->copyOfTheReference($this->dir.'/deployed');
        File::put($deployed.'/my-local-module.mjs', "export const x = 1;\n");   // extra files are not a finding

        $this->writeAgentWithChannelServerPath($deployed);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('is current (deployed ', $out);
        $this->assertStringContainsString('has its entry file and node_modules', $out);
        $this->assertSame(1, substr_count($out, 'was NOT launch-tested'));
        $this->assertStringContainsString('1 finding(s) reported `unvalidated`', $out);
    }

    public function test_check_no_longer_enumerates_the_reference_file_set(): void
    {
        // The retirement, asserted where an operator would see it: none of the
        // completeness leg's vocabulary survives in the output, on the very fixture
        // that used to produce all of it.
        $deployed = $this->copyOfTheReference($this->dir.'/deployed', omit: ['README.md']);
        $this->writeAgentWithChannelServerPath($deployed);

        $code = Artisan::call('bridge:check');
        $out = Artisan::output();
        $this->assertSame(0, $code);
        // POSITIVE CONTROL: five absence assertions are worth nothing if the snapshot
        // legs never ran at all on this fixture (a mis-declared path, an early return).
        // Prove the run reached them before reading anything into their silence.
        $this->assertStringContainsString('is current (deployed ', $out);
        $this->assertStringContainsString('has its entry file and node_modules', $out);
        $this->assertStringNotContainsString('is MISSING', $out);
        $this->assertStringNotContainsString('whole-directory copy of', $out);
        $this->assertStringNotContainsString('holds every file', $out);
        $this->assertStringNotContainsString('could not be checked at all', $out);
        $this->assertStringNotContainsString('reference set', $out);
    }

    // ─── DL-217 board_tools probes ───────────────────────────────────────────

    private function writeSecret(string $path, string $value): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $value);
        chmod($path, 0o600);
    }

    private function writeBoardToolsAgent(string $name, string $tokenValue, int $swimlaneId = 4, int $createStageId = 55): void
    {
        $tokenFile = $this->dir."/{$name}-tools-token";
        $this->writeSecret($tokenFile, $tokenValue);
        $this->seat($name, crc32($name));
        File::put($this->dir."/{$name}.yml", "subscriptions: []\n"
            ."board_tools:\n  enabled: true\n  transport: http\n  auth:\n    token_path: {$tokenFile}\n  board_id: 10\n  swimlane_id: {$swimlaneId}\n  create_stage_id: {$createStageId}\n");
    }

    private function fakeBoardOk(): void
    {
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1]], 'meta' => ['total' => 1]]),
            '*/boards/10/preload.json' => Http::response(['data' => [
                'swimlanes' => [['id' => 4], ['id' => 9]],
                'workflows' => [['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1], ['id' => 55, 'name' => 'Doing', 'position' => 2]]]],
            ]]),
            '*/tasks/by-ref.json*' => Http::response(['data' => []]),
        ]);
    }

    public function test_check_warns_when_board_tools_swimlane_not_on_board(): void
    {
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl', 'tok-impl-1', swimlaneId: 999);      // 999 not on the board
        $this->fakeBoardOk();

        $this->artisan('bridge:check')
            ->expectsOutputToContain('swimlane_id 999 is not on board 10')
            ->assertExitCode(0);   // warn, never fail
    }

    public function test_check_fails_when_board_tools_token_collides(): void
    {
        // Under default-ON a token collision is a broken enablement (tools DEAD for
        // both agents), so bridge:check FAILs — the opt-in-era WARN (exit 0) is
        // superseded (DL-217 v5/v7). Reverting the resolver's problem to a warn
        // reds this on the exit code.
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl-a', 'same-token');
        $this->writeBoardToolsAgent('impl-b', 'same-token');
        $this->fakeBoardOk();

        $this->artisan('bridge:check')
            ->expectsOutputToContain('the same auth token is shared by multiple agents')
            ->assertExitCode(1);
    }

    public function test_check_healthy_board_tools_reports_ok(): void
    {
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl', 'tok-impl-1');
        $this->fakeBoardOk();

        $this->artisan('bridge:check')
            ->expectsOutputToContain('board_tools: agent impl: writeback token can see board 10')
            ->assertExitCode(0);
    }

    public function test_check_fails_on_a_suppressed_default_board_tools_block(): void
    {
        // A DEFAULT-class block (no enabled key) that cannot be satisfied is INERT
        // (enabled=false) — the only place its failure surfaces is the all-configs
        // suppressedReason scan. See it fail once (canon #9): reverting the scan reds
        // this on the exit code. Missing swimlane_id on an HTTP channel → suppressed.
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        File::put($this->dir.'/impl.yml', "subscriptions: []\n"
            ."channel:\n  url: http://127.0.0.1:8788\n  auth:\n    token_path: /secrets/channel-token\n"
            ."board_tools:\n  board_id: 10\n  create_stage_id: 55\n");   // no swimlane_id
        $this->fakeBoardOk();

        $this->artisan('bridge:check')
            ->expectsOutputToContain('a default-on block could not be satisfied')
            ->assertExitCode(1);
    }

    // ─── card#8973 / DL-360: the LOST-block leg, end to end ──────────────────

    /**
     * ⭐ THE WHOLE CARD, DRIVEN THROUGH THE REAL COMMAND. The five states below all render as
     * "this agent has no enabled board_tools block" to every other leg in this plane, and
     * before this card `bridge:check` printed the same silence and the same exit 0 for every
     * one of them. Written as ONE test because the sequence IS the subject: each step's
     * verdict is only meaningful against the step before it, and split into five tests each
     * would pass against a leg stuck on its own answer.
     */
    public function test_check_reports_a_lost_board_tools_block_and_the_retirement_that_silences_it(): void
    {
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl', 'tok-impl-1');
        $this->fakeBoardOk();

        // 1. An enabled block: the run RECORDS the sighting, and says nothing about it.
        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('block LOST')
            ->assertExitCode(0);
        $row = BoardToolsConfigSeen::query()->where('agent', 'impl')->sole();
        $this->assertNotNull($row->last_seen_at);
        $this->assertNull($row->retired_reason);

        // 2. The block is gone from a config that is still there: FAIL, and the NEXT STEPS
        //    block must NOT also print the `no_block` line for that agent — its own advice
        //    ("put `board_tools:` with `enabled: false`") would MUTE the failure printed two
        //    lines above.
        File::put($this->dir.'/impl.yml', "subscriptions: []\n");
        $this->artisan('bridge:check')
            ->expectsOutputToContain('board_tools: agent impl: block LOST')
            ->doesntExpectOutputToContain('so this agent has no board window at all')
            ->assertExitCode(1);

        // 3. The operator states the decommission: exit 0, and the line CONFIRMS THE ROW.
        File::put($this->dir.'/impl.yml', "subscriptions: []\n"
            ."board_tools:\n  retired: \"2026-09-08 — seat decommissioned\"\n");
        $this->artisan('bridge:check')
            ->expectsOutputToContain('board_tools: agent impl: RETIRED — 2026-09-08 — seat decommissioned (tombstone on record)')
            ->doesntExpectOutputToContain('block LOST')
            ->assertExitCode(0);

        // 4. The YAML is deleted, as the RETIRED line authorises: silent, and the decision
        //    outlives the file that stated it.
        File::delete($this->dir.'/impl.yml');
        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('block LOST')
            ->doesntExpectOutputToContain('RETIRED')
            ->assertExitCode(0);
        $this->assertSame('2026-09-08 — seat decommissioned', BoardToolsConfigSeen::query()->where('agent', 'impl')->sole()->retired_reason);
    }

    /**
     * ⛔ AN EXPLICIT `enabled: false` IS A DECISION ONLY WHILE THE BLOCK IS PRESENT. Deleting
     * a declining seat's YAML re-opens the question, because a deleted seat is a
     * DECOMMISSION and the product asks for the decommission to be stated — the tombstone is
     * the statement, and `enabled: false` is not one once there is no file to read it from.
     */
    public function test_a_declining_seat_whose_yaml_is_deleted_becomes_a_lost_block(): void
    {
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl', 'tok-impl-1');
        $this->fakeBoardOk();
        $this->artisan('bridge:check')->assertExitCode(0);

        File::put($this->dir.'/impl.yml', "subscriptions: []\n"
            ."board_tools:\n  enabled: false\n");
        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('block LOST')
            ->assertExitCode(0);

        File::delete($this->dir.'/impl.yml');
        // ⛔ CAPTURED RATHER THAN MATCHED, and the reason is a harness trap rather than a
        // style choice: `expectsOutputToContain()` installs one Mockery expectation per
        // substring against `doWrite`, so two substrings that both match the SAME line leave
        // the second unconsumed and the test fails claiming the output does not contain it.
        // Both phrases below are on one line, which is the point of asserting them together.
        $exit = Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('board_tools: agent impl: block LOST', $out);
        $this->assertStringContainsString('recreate impl.yml holding only `board_tools: {retired:', $out);
    }

    /**
     * ⛔ THE OPERATOR RULING (DL-360) ON THE REAL COMMAND: a `board_tools_client_calls` row
     * alone never FAILs. That row is stamped indistinguishably by `--probe-tools`,
     * `--self-cert` and a hand-run `bridge:tools-call`, so an agent probed once and later
     * renamed or removed carries one forever — and reading it as "this seat had a block"
     * would flip `bridge:check`'s exit code on installs nobody had touched, the moment they
     * upgraded to this release.
     */
    public function test_a_client_calls_row_for_a_vanished_agent_does_not_flip_the_exit_code(): void
    {
        BoardToolsClientCall::query()->create([
            'agent' => 'ghost-agent', 'transport' => 'ssh',
            'call_provenance' => CallProvenance::Sshd, 'last_success_at' => now()->subDay(),
        ]);
        $this->assertSame(0, BoardToolsConfigSeen::query()->count(), 'the fixture wrote a config-seen row, so this says nothing about the client-calls row alone');

        $this->artisan('bridge:check')
            ->doesntExpectOutputToContain('ghost-agent')
            ->assertExitCode(0);
    }

    public function test_check_fails_on_an_unreadable_board_tools_bearer(): void
    {
        // Under default-ON a dead bearer is a broken enablement → FAIL (was WARN/exit
        // 0). The enabled agent's token file is removed, so the resolver accumulates a
        // unreadable-bearer problem the check renders as an error.
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl', 'tok-impl-1');
        File::delete($this->dir.'/impl-tools-token');   // bearer now unreadable
        $this->fakeBoardOk();

        $this->artisan('bridge:check')
            ->expectsOutputToContain('board tools disabled for this agent')
            ->assertExitCode(1);
    }

    // ─── DL-217 bridge:check --probe-tools live probe ────────────────────────

    /**
     * Board-config fakes (writeback token board reads) PLUS the live tool-call
     * endpoint fake, so bridge:check --probe-tools is otherwise clean and the exit
     * code is driven by the probe alone.
     *
     * @param  array<string, mixed>  $endpointResponse
     */
    private function fakeProbe(string $endpoint, array $endpointResponse, int $status = 200): void
    {
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => [
                'swimlanes' => [['id' => 4], ['id' => 9]],
                'workflows' => [['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1], ['id' => 55, 'name' => 'Doing', 'position' => 2]]]],
            ]]),
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1]], 'meta' => ['total' => 1]]),
            '*/tasks/by-ref.json*' => Http::response(['data' => []]),
            $endpoint => Http::response($endpointResponse, $status),
        ]);
    }

    public function test_check_probe_tools_reports_ok_on_scoped_200(): void
    {
        $endpoint = 'http://127.0.0.1/agent-tools/call';
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl', 'tok-impl-1');   // board 10, swimlane 4
        $this->fakeProbe($endpoint, ['ok' => true, 'tool' => 'board_my_cards', 'result' => [
            'board_id' => 10, 'swimlane_id' => 4, 'cards_by_stage' => ['Backlog' => []],
        ]]);

        $this->artisan('bridge:check', ['--probe-tools' => $endpoint])
            ->expectsOutputToContain('window scoped to board 10 / swimlane 4')
            ->assertExitCode(0);
    }

    public function test_check_probe_tools_403_names_the_loopback_cause_and_fails(): void
    {
        $endpoint = 'http://bad-host/agent-tools/call';
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl', 'tok-impl-1');
        $this->fakeProbe($endpoint, ['ok' => false, 'error' => 'this endpoint is reachable from loopback only'], 403);

        $this->artisan('bridge:check', ['--probe-tools' => $endpoint])
            ->expectsOutputToContain('loopback gate refused')
            ->assertExitCode(1);
    }

    public function test_check_probe_tools_401_names_the_token_path_and_fails(): void
    {
        $endpoint = 'http://127.0.0.1/agent-tools/call';
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl', 'tok-impl-1');
        $this->fakeProbe($endpoint, ['ok' => false, 'error' => 'unrecognized bearer token'], 401);

        $this->artisan('bridge:check', ['--probe-tools' => $endpoint])
            ->expectsOutputToContain('bearer rejected')
            ->assertExitCode(1);
    }

    public function test_check_probe_tools_identity_mismatch_fails(): void
    {
        $endpoint = 'http://127.0.0.1/agent-tools/call';
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl', 'tok-impl-1');   // configured swimlane 4
        // The endpoint returns a window scoped to a DIFFERENT swimlane (99) than config.
        $this->fakeProbe($endpoint, ['ok' => true, 'tool' => 'board_my_cards', 'result' => [
            'board_id' => 10, 'swimlane_id' => 99, 'cards_by_stage' => [],
        ]]);

        $this->artisan('bridge:check', ['--probe-tools' => $endpoint])
            ->expectsOutputToContain('IDENTITY MISMATCH')
            ->assertExitCode(1);
    }

    public function test_check_probe_tools_missing_bearer_fails(): void
    {
        // An enabled agent with no minted bearer is a BROKEN enablement — the probe
        // certifies before the operator flips traffic on, so it must fail, not warn.
        $endpoint = 'http://127.0.0.1/agent-tools/call';
        config(['bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3']);
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeBoardToolsAgent('impl', 'tok-impl-1');
        File::delete($this->dir.'/impl-tools-token');
        $this->fakeProbe($endpoint, ['ok' => true]);

        $this->artisan('bridge:check', ['--probe-tools' => $endpoint])
            ->expectsOutputToContain('cannot certify this agent')
            ->assertExitCode(1);
    }

    // ─── DL-217 bridge:provision-tools ───────────────────────────────────────

    private function writeToolsAgentYaml(string $name, string $tokenPath, bool $enabled = true): void
    {
        $block = $enabled
            ? "board_tools:\n  enabled: true\n  transport: http\n  auth:\n    token_path: {$tokenPath}\n  board_id: 10\n  swimlane_id: 4\n  create_stage_id: 55\n"
            : '';
        $this->seat($name, crc32($name));
        File::put($this->dir."/{$name}.yml", "subscriptions: []\n".$block);
    }

    public function test_provision_tools_mints_an_absent_bearer_0600(): void
    {
        $tokenPath = $this->dir.'/impl-board-tools-token';
        $this->writeToolsAgentYaml('impl', $tokenPath);
        $this->assertFileDoesNotExist($tokenPath);

        $this->artisan('bridge:provision-tools')
            ->expectsOutputToContain('MINTED')
            ->assertExitCode(0);

        $this->assertFileExists($tokenPath);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($tokenPath)), -4));
        $this->assertSame(64, strlen(trim((string) file_get_contents($tokenPath))));   // bin2hex(32) = 64 hex chars
    }

    public function test_provision_tools_prints_the_ssh_setup_packet(): void
    {
        // card#8971 / DL-357: the ssh branch prints the per-agent SETUP PACKET, not the
        // two `--role a|b` invocations it grew from. This is the REGRESSION half — that
        // the ssh transport still mints no bridge-side secret, still exits 0, and still
        // carries both role invocations somewhere in what it prints. Every branch of the
        // packet itself (sudo-or-not, the root refusal, the ref line, --pubkey-from) is
        // driven through the bound seams in ProvisionToolsPacketTest; this test
        // deliberately binds nothing, so it also witnesses that the real
        // SystemSshProbeEnvironment / SystemGitRefProbe pair renders SOMETHING rather
        // than throwing on a host where neither answer is knowable.
        File::put($this->dir.'/impl.yml', "subscriptions: []\n"
            ."board_tools:\n  transport: ssh\n  ssh_account: bridge-user\n  board_id: 10\n  swimlane_id: 4\n  create_stage_id: 55\n");

        $script = base_path('bin/provision-board-tools.py');

        Artisan::call('bridge:provision-tools');
        $out = Artisan::output();

        $this->assertStringContainsString('BOARD-TOOLS SETUP PACKET — agent impl (ssh transport)', $out);
        $this->assertStringContainsString('forced command runs as: bridge-user', $out);
        // Both legs are still named — the seat's --role b, and the operator's --role a.
        $this->assertStringContainsString('--role b --agent impl --ssh-target bridge-user@<host-A>', $out);
        $this->assertStringContainsString("python3 {$script} --role a --agent impl", $out);
        // The five actors-and-steps spine.
        foreach (['STEP 1 — SEAT AGENT impl', 'STEP 2 — PM', 'STEP 4 — SEAT AGENT impl', 'STEP 5 — PM'] as $step) {
            $this->assertStringContainsString($step, $out);
        }
        // The old generated-bash scaffold (+ its prefix-only pubkey guard, #5033) is gone.
        $this->assertStringNotContainsString('HOST_B_PUBKEY', $out);
        $this->assertStringNotContainsString('ecdsa-*|ssh-*|sk-*', $out);
        // And so is the stale Windows-gating claim the old guidance printed (card#8971).
        $this->assertStringNotContainsString('Windows host-B is spec-complete', $out);

        // No bridge-side token file was created for the ssh agent.
        $this->assertFileDoesNotExist($this->dir.'/impl-board-tools-token');
    }

    public function test_provision_tools_never_prints_the_token_value(): void
    {
        $tokenPath = $this->dir.'/impl-board-tools-token';
        $this->writeToolsAgentYaml('impl', $tokenPath);

        // ⛔ THE MINT RUN IS THE ONE THAT CAN LEAK, and it was the one this test did not read
        // (card#7471). The value does not exist until the mint prints, so the fluent
        // `doesntExpectOutputToContain($value)` could only ever be pointed at the SECOND,
        // already-minted run — whose branch does not hold the secret at all. Captured output
        // has no such ordering problem: mint, then read the buffer and the file, then compare.
        $this->assertSame(0, Artisan::call('bridge:provision-tools'));
        $mintOutput = Artisan::output();
        $value = trim((string) file_get_contents($tokenPath));

        // POSITIVE CONTROL: without it an absence over an empty buffer certifies a command that
        // printed nothing — or never minted — as discreet.
        $this->assertSame(64, strlen($value), 'no bearer was minted, so there is no value to look for');
        $this->assertStringContainsString('MINTED', $mintOutput);
        $this->assertStringNotContainsString($value, $mintOutput);

        // …and the already-minted run, whose message names the same path a second time.
        $this->artisan('bridge:provision-tools')
            ->doesntExpectOutputToContain($value)
            ->assertExitCode(0);
    }

    public function test_provision_tools_leaves_an_existing_secure_bearer_alone(): void
    {
        $tokenPath = $this->dir.'/impl-board-tools-token';
        $this->writeToolsAgentYaml('impl', $tokenPath);
        $this->writeSecret($tokenPath, 'already-here');   // gitleaks:allow — test fixture

        $this->artisan('bridge:provision-tools')
            ->expectsOutputToContain('already minted')
            ->assertExitCode(0);

        $this->assertSame('already-here', trim((string) file_get_contents($tokenPath)));
    }

    public function test_provision_tools_fails_on_insecure_bearer_perms(): void
    {
        $tokenPath = $this->dir.'/impl-board-tools-token';
        $this->writeToolsAgentYaml('impl', $tokenPath);
        File::put($tokenPath, 'exposed');   // gitleaks:allow — test fixture
        chmod($tokenPath, 0o644);           // group/world-readable

        $this->artisan('bridge:provision-tools')
            ->expectsOutputToContain('FAIL')
            ->assertExitCode(1);
    }

    public function test_provision_tools_dry_run_mints_nothing(): void
    {
        $tokenPath = $this->dir.'/impl-board-tools-token';
        $this->writeToolsAgentYaml('impl', $tokenPath);

        $this->artisan('bridge:provision-tools', ['--dry-run' => true])
            ->expectsOutputToContain('DRY-RUN')
            ->assertExitCode(0);

        $this->assertFileDoesNotExist($tokenPath);
    }

    /** card#11261 — a token pasted as `board_tools.auth.token_path` is not printed by the command. */
    public function test_provision_tools_never_prints_a_token_pasted_as_the_bearer_path(): void
    {
        $pasted = PastedTokenFixture::value();
        $this->writeToolsAgentYaml('impl', $pasted);

        $this->assertSame(0, Artisan::call('bridge:provision-tools', ['--dry-run' => true]));
        $out = Artisan::output();

        $this->assertStringNotContainsString($pasted, $out);
        $this->assertMatchesRegularExpression('/DRY-RUN — would mint a new bearer at <a credential-shaped value, sha256:[0-9a-f]{8}>/', $out);
    }

    public function test_provision_tools_fails_both_agents_on_token_collision(): void
    {
        $shared = $this->dir.'/shared-board-tools-token';
        $this->writeToolsAgentYaml('impl-a', $shared);
        $this->writeToolsAgentYaml('impl-b', $shared);
        $this->writeSecret($shared, 'same-token');   // gitleaks:allow — test fixture

        $this->artisan('bridge:provision-tools')
            ->expectsOutputToContain('impl-a, impl-b')
            ->assertExitCode(1);
    }

    public function test_provision_tools_skeleton_for_named_agent_without_block(): void
    {
        File::put($this->dir.'/impl.yml', "subscriptions: []\n");

        $this->artisan('bridge:provision-tools', ['--agent' => 'impl'])
            ->expectsOutputToContain('board_tools:')
            ->assertExitCode(1);
    }

    public function test_provision_tools_skips_agent_without_block_when_unfiltered(): void
    {
        File::put($this->dir.'/impl.yml', "subscriptions: []\n");

        $this->artisan('bridge:provision-tools')
            ->expectsOutputToContain('no board_tools block')
            ->assertExitCode(0);
    }

    public function test_provision_tools_skips_a_channel_token_reuse_agent(): void
    {
        // Default-ON reuse: a DEFAULT board_tools block (no explicit auth.token_path)
        // on an HTTP channel reuses the channel token as the bearer — there is nothing
        // to mint (the command is the explicit-override path). Minting into the channel
        // token file would clobber channel auth, so it must SKIP.
        $channelTokenFile = $this->dir.'/impl-channel-token';
        $this->writeSecret($channelTokenFile, 'chan-token');   // gitleaks:allow — test fixture
        File::put($this->dir.'/impl.yml', "subscriptions: []\n"
            ."channel:\n  url: http://127.0.0.1:8788\n  auth:\n    token_path: {$channelTokenFile}\n"
            ."board_tools:\n  transport: http\n  board_id: 10\n  swimlane_id: 4\n  create_stage_id: 55\n");

        $this->artisan('bridge:provision-tools')
            ->expectsOutputToContain('reuses the channel token')
            ->assertExitCode(0);

        // The channel token file is untouched (never minted over).
        $this->assertSame('chan-token', trim((string) file_get_contents($channelTokenFile)));
    }
}
