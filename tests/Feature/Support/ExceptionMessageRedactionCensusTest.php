<?php

namespace Tests\Feature\Support;

use App\Bridge\Support\SecretScrubber;
use Illuminate\Http\Client\RequestException;
use Tests\Support\SourceScan;
use Tests\TestCase;
use Throwable;

/**
 * Every place in `app/` that reads an exception's TEXT has a ruling: the text goes through
 * `App\Bridge\Support\RedactedErrorText::of()`, or the exception provably cannot be a
 * `RequestException` (card#9486, DL-389).
 *
 * ⛔ WHY. A `RequestException`'s message carries a body summary already cut at
 * `RequestException::$truncateAt`. Relayed raw, it puts an upstream body into a log, a DB column
 * or an operator's terminal UNREDACTED; relayed through a redactor, a credential cut at that
 * truncation still survives. Both are the same defect, so the population is every READ of the
 * text, redactor or not.
 *
 * THE POPULATION — exactly {@see self::siteAt()}'s predicate, over every `*.php` under `app/`:
 *  - a `getMessage` or `__toString` method call through `->` or `?->`, whatever it is called on
 *    (so `$e->getPrevious()->getMessage()` is a site);
 *  - an OPERAND in one of these positions: after a `(string)` cast, after `=>` (a keyed array
 *    value), on either side of a `.` concatenation or after `.=` (both call `__toString()`), or as
 *    an unkeyed element of an array literal (`[$e]`, `[$x, $e]` — not an index, a call argument
 *    or a key). An OPERAND is a VARIABLE, optionally followed by a chain of `->getPrevious()` /
 *    `?->getPrevious()` calls and by nothing else (no further `->`, `?->`, `::`, `[` or `(`),
 *    where the variable is BOUND: by an enclosing `catch` (any declared types), or by a
 *    parameter of the enclosing named function whose declared type names a `Throwable` class
 *    (union and nullable types included) or is `mixed`/`object`, untyped (an attribute such as
 *    `#[\SensitiveParameter]` is not a type), or cannot be resolved. A
 *    parameter typed only with scalars, arrays or non-`Throwable` classes cannot hold an exception
 *    and binds nothing. `'exception' => $e` is the log-context shape this catches: the log
 *    formatter renders the object with its raw message.
 *
 * THE RULING, per site, is one of two:
 *  - {@see self::BINDING_EXCLUDES_REQUEST_EXCEPTION} — CHECKED, not trusted: the site's binding (a
 *    `catch` or a parameter) declares only types that resolve to a loadable class `RequestException`
 *    is not an instance of. What bounds such a message is stated per TYPE in {@see self::TYPE_BOUNDS},
 *    which must name every type the rulings rely on.
 *  - a reason string — for a site that is not in a `catch`: the primitive's own read, and the
 *    `mixed`-parameter casts and values the predicate binds but no type can rule on.
 * Migrating a site removes it from the population: `RedactedErrorText::of($e)` reads no text here.
 *
 * ⚠ WHAT THAT PREDICATE DOES NOT REACH, stated so a green is not read as more:
 *  - An exception object handed on in any other position — `throw $e`, `previous: $e`,
 *    `report($e)`, a positional or named call argument, a `return`, a ternary or `??` arm. One that
 *    escapes to Laravel's exception handler, directly or as any exception's `previous`, is covered
 *    by the report registrations in `bootstrap/app.php` (`RequestExceptionReportingTest`), not by
 *    this census.
 *  - A variable bound some other way (`$err = $e; … 'exception' => $err`, a closure's `use`, a
 *    property), a closure's parameters (a site inside a closure is checked against the ENCLOSING
 *    named function's parameters), and string interpolation of the object itself.
 *  - A read inside a string that is executed elsewhere (a nowdoc run in a subprocess).
 *  - Type names resolve through the file's own `namespace` and top-level `use` imports; a type that
 *    does not resolve to a loadable class fails the ruling check rather than passing it.
 */
class ExceptionMessageRedactionCensusTest extends TestCase
{
    private const BINDING_EXCLUDES_REQUEST_EXCEPTION = true;

    /**
     * What bounds the text of each exception type a {@see self::BINDING_EXCLUDES_REQUEST_EXCEPTION}
     * ruling relies on. Keyed by FQCN.
     *
     * @var array<class-string, string>
     */
    private const TYPE_BOUNDS = [
        'App\Bridge\ClientUpdate\InstallLogRefused' => 'composed by InstallLogEntry / SeatClientLedger from their own refusal vocabulary over a client_report: an entry index, a field name, a seq number and fixed phrases — never the line itself (card#10567 / DL-432)',
        'App\Bridge\Exceptions\ChannelTokenException' => 'a local channel-token read fault, composed by ChannelToken from a path and a file-read fault',
        'App\Bridge\Exceptions\CiRunsReadException' => 'composed by CiAwaitService::githubRead() from a GitHub status code and a fixed phrase, a TokenResolution problem (already reduced at its producer), the token\'s source and its file path through PastedSecretShape::displayPathSetting() (card#11600), or RedactedErrorText::of() over a ConnectionException / UnexpectedValueException — never a response body or a token (card#11200 / DL-452)',
        'App\Bridge\Exceptions\ConfigException' => 'composed by this app from its own config files and env; a wrap site that builds one from another exception is itself a site here',
        'App\Bridge\Exceptions\InsecureSecretPermsException' => 'a local secret-file mode check: the path and its octal mode',
        'App\Bridge\Exceptions\PathResolvesToNoFileException' => 'an UnreadableFileException subtype raised only by UntrustedPathContents for a path that resolves to no bytes (a directory, FIFO, socket or device, a dangling or looping symlink chain): the subject, the path and its own fixed phrase',
        'App\Bridge\Exceptions\MalformedStateFileException' => 'a local state-file parse fault: the record\'s own path and a fixed problem phrase',
        'App\Bridge\Exceptions\ToolRefusalException' => 'composed by a board tool from its own refusal vocabulary',
        'App\Bridge\Exceptions\UnreadableFileException' => 'a local file read fault: the subject and path plus a fixed sentence — `permissionsFault()`\'s, or one of `UntrustedPathContents`\'s own refusals (file type, size, inode); both reads are `@`-suppressed, so no PHP warning text reaches it',
        'App\Bridge\Exceptions\UnreadableSecretException' => 'a local secret-file read fault: an UnreadableFileException\'s text over the path this install configured, re-typed by TokenFile',
        'App\Bridge\Scheduling\JobSpecException' => 'composed by JobSpec from options the operator typed',
        'App\Bridge\Validation\EndpointValidationException' => 'composed by this app\'s own endpoint validators from a configured URL or socket path',
        'Error' => 'a PHP engine error (ArgumentCountError from `new $class`) about a classifier class this install configured',
        'Illuminate\Database\QueryException' => 'a PDO/driver error from this install\'s own database, with the SQL this app wrote',
        'PDOException' => 'a PDO driver error opening or using this install\'s own database connection — the DSN host/port and the driver\'s own text, no SQL and no response body',
        'JsonException' => 'PHP\'s own json_decode() diagnosis, from a fixed table (`Syntax error`, `Malformed UTF-8 characters, possibly incorrectly encoded`, `Control character error, …`, `Maximum stack depth exceeded`) — measured to carry none of the bytes it was decoding',
        'Symfony\Component\Yaml\Exception\ParseException' => 'the YAML parser\'s position and snippet of this install\'s own agent config file',
        'UnexpectedValueException' => 'composed by ClientCapabilities from the checked-in resources/client-capabilities.json: a fixed phrase naming the table path or a field and the version string stored there; or by ReleaseGateHold::declares(): a fixed phrase naming the declaration file and key, never the file\'s content. Each site catching it tries nothing that throws it otherwise',
    ];

    /**
     * EVERY derived site → {@see self::BINDING_EXCLUDES_REQUEST_EXCEPTION}, or the reason a site with
     * no such catch reads the text raw.
     *
     * @var array<string, true|string>
     */
    private const RULINGS = [
        // A `mixed` parameter binds a site because the predicate cannot tell a payload value from an
        // exception; each of these is a decoded webhook or kanban field, never a Throwable.
        'Bridge/Adapters/AbstractWebhookAdapter.php::scalarToString#1' => 'mixed $value is an envelope field; the cast sits behind an is_scalar() guard that throws otherwise',
        'Bridge/Classifiers/InboxOnlyClassifier.php::scalar#1' => 'mixed $value is a payload field; the cast is behind is_scalar()',
        'Bridge/Handlers/KanbanDependabotCardHandler.php::restampNames#1' => 'mixed $title is the payload\'s pr_title, written as a card name; the only caller passes $p[\'pr_title\']',
        'Bridge/Handlers/KanbanMoveCardHandler.php::dlNumberOf#1' => 'mixed $value is a card payload dl_number; the cast is behind is_scalar()',
        'Bridge/Tools/BoardCardProjection.php::capDescription#1' => 'mixed $raw is a board row\'s description; the cast is behind is_scalar()',
        'Bridge/Tools/BoardCallRefusal.php::errorEntries#1' => 'mixed $value is a value decoded from a board 422 body\'s `errors`; the array literal holds it only behind is_string()',
        'Bridge/Check/Checks/BoardToolsHttpProbeCheck.php::bearerOf#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Check/Checks/ChannelTransportCheck.php::markerLeg#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        // card#11200 / DL-452: a ConfigException naming the BRIDGE_CI_AWAIT_TTL value read (the check and the
        // tool), an agent-config ConfigException (the tool), and a CiRunsReadException whose message the
        // service composed from a status or an already-redacted error (the evaluate arm; its #2 is the
        // same caught exception handed on whole as `unreadable`, card#11600).
        'Bridge/Check/Checks/CiAwaitsCheck.php::configValues#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Check/Checks/WritebackAlertChannelCheck.php::run#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/CiAwait/CiAwaitService.php::evaluate#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/CiAwait/CiAwaitService.php::evaluate#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/CiAwait/CiRedNotice.php::startedByCommit#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/ClientUpdate/ClientUpdateDoor.php::report#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/ClientUpdate/SeatClientLedger.php::report#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Handlers/ChannelPushHandler.php::handle#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Handlers/ChannelPushHandler.php::validateLocalhostUrl#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Handlers/ChannelPushHandler.php::validateSocketPath#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/IdleNudge/IdleNudgeConfig.php::fromConfig#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/IdleNudge/IdleNudgeConfig.php::fromConfig#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Provision/WebhookProvisioner.php::ensureMatchedSubscription#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Provision/WritebackIdentityOffer.php::compareOtherTokens#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Provision/WritebackIdentityOffer.php::prepare#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Provision/WritebackIdentityOffer.php::prepare#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Scheduling/Handlers/IdleNudgeJob.php::unseenLines#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Support/AgentConfig.php::fromArray#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Support/AgentConfig.php::load#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Support/AgentRegistry.php::readSharedIdentities#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Support/BoardToolsConfig.php::fromArray#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Support/ChannelToken.php::read#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        // `ClassifierResolver::for()`: a method named `for` tokenizes as T_FOR, so `SourceScan` keys its arm to the file scope.
        'Bridge/Support/ClassifierResolver.php::(file scope)#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Support/CoordConfigFile.php::read#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Support/CoordConfigFile.php::read#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Support/CoordCredentialStore.php::at#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Support/CoordCredentialStore.php::at#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Support/RedactedErrorText.php::of#1' => 'the primitive\'s own non-RequestException branch — the one read that is the redaction, not a relay of it',
        'Bridge/Support/TokenFile.php::readTrimmed#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/BoardCardRank.php::forBoard#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/BoardCorrectCardTool.php::installHoldTags#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/BoardSearchTool.php::homeLanes#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/BoardTakeCardTool.php::inProgressColumn#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/BoardTakeCardTool.php::refuseIfFinished#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/BoardToolAgentResolver.php::readToken#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/BoardToolAgentResolver.php::readToken#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/BoardToolDispatcher.php::dispatch#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/BoardToolDispatcher.php::dispatch#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/BoardToolDispatcher.php::dispatch#3' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/CiAwaitTool.php::callAsSeat#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/CiAwaitTool.php::callAsSeat#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/ClientUpdateClause.php::fromBundledTable#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/SeatKanbanUser.php::lookup#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Tools/ToolCallBody.php::parse#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Writeback/GitHubWriteDebt.php::read#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Writeback/ReleaseGateHold.php::holdsWith#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Writeback/WritebackAlertNotifier.php::push#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Writeback/WritebackClientFactory.php::make#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Bridge/Writeback/WritebackConfig.php::load#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/BridgeCommand.php::guardDatabase#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/BridgeCommand.php::guardDatabase#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/JobsCommand.php::add#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/ProvisionCommand.php::handle#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/ProvisionCommand.php::handle#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        // card#9528: the per-subscription api_base_url validation, which used to throw out of
        // `handle()` and kill `--list` with a stack trace. It catches `ConfigException` only.
        'Console/Commands/Bridge/ProvisionCommand.php::handle#3' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/ProvisionCommand.php::receiverBaseRefusal#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/ProvisionToolsCommand.php::handle#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/ReconcileCommand.php::reconcile#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/GitHubOwedCommand.php::owedInScope#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/GitHubOwedCommand.php::owedInScope#2' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/ReplayCommand.php::handleGuarded#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/SignCommand.php::body#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
        'Console/Commands/Bridge/ToolsCallCommand.php::handle#1' => self::BINDING_EXCLUDES_REQUEST_EXCEPTION,
    ];

    public function test_every_read_of_an_exceptions_text_in_app_carries_a_ruling(): void
    {
        $found = SourceScan::sitesInApp(self::siteAt(...));
        ksort($found);
        $ruled = self::RULINGS;
        ksort($ruled);

        $this->assertSame(
            array_keys($ruled),
            array_keys($found),
            'the set of places in app/ that read an exception\'s text is not the set this class has a ruling for. '
            .'A NEW site routes the text through RedactedErrorText::of($e) — a RequestException message carries a '
            .'response-body summary already truncated, so relaying it raw or redacting it afterwards can leak a '
            .'credential — or sits in a catch that cannot hold a RequestException and is ruled so. A ruling whose '
            .'site is gone is stale: delete it.',
        );
    }

    public function test_each_ruling_matches_what_its_site_catches(): void
    {
        $relied = [];
        foreach (SourceScan::sitesInApp(self::siteAt(...)) as $site => $binding) {
            $ruling = self::RULINGS[$site] ?? null;
            if ($ruling === null) {
                continue;   // the set leg above owns an unruled site
            }
            if ($ruling !== self::BINDING_EXCLUDES_REQUEST_EXCEPTION) {
                $this->assertNotSame('', trim($ruling), "{$site} has an empty reason.");
                $this->assertNotSame('catch', $binding['by'], "{$site} sits in a catch — rule it by its catch types, or migrate it.");

                continue;
            }
            $this->assertNotSame('none', $binding['by'], "{$site} is ruled by its binding, but reads text from a variable nothing binds — migrate it to RedactedErrorText::of().");
            foreach ($binding['types'] as $type) {
                $this->assertTrue(self::excludesRequestException($type), "{$site} is ruled as unable to hold a RequestException, but it catches {$type}, which can — migrate it to RedactedErrorText::of().");
                $relied[$type] = true;
            }
        }

        ksort($relied);
        $bounds = self::TYPE_BOUNDS;
        ksort($bounds);
        $this->assertSame(array_keys($bounds), array_keys($relied), 'every exception type a ruling relies on names what bounds its text, and no bound is kept for a type nothing relies on.');
    }

    /**
     * The instrument's control, on a fixture whose answer is known: both site shapes and both
     * bindings found; prose, strings, a migrated read and an unbound value skipped; types resolved
     * through the file's imports.
     */
    public function test_the_scanner_finds_every_read_and_resolves_its_binding(): void
    {
        $source = <<<'PHP'
        <?php
        namespace App\Fixture;

        use App\Bridge\Exceptions\ConfigException as Cfg;
        use Throwable;

        class Fixture
        {
            /** A docblock naming $e->getMessage() and 'exception' => $e. */
            public function reads(): void
            {
                try {
                } catch (Cfg $e) {
                    // $e->getMessage()
                    $a = $e->getMessage();
                } catch (Throwable $e) {
                    Log::warning('x', ['exception' => $e, 'm' => RedactedErrorText::of($e), 'c' => $e::class]);
                    $b = (string) $e;
                    $c = '$e->getMessage()';
                }
            }

            public function passed(\Exception $e, string $s): string
            {
                $this->x(['e' => $e, 's' => $s]);

                return $e?->getPrevious()?->__toString() ?? (string) $s;
            }

            public function typed(\Illuminate\Http\Client\RequestException $r, ?\Throwable $t, Cfg|null $c, \ArrayObject $o, $u): void
            {
                Log::warning('x', ['r' => $r, 't' => $t?->getPrevious(), 'c' => $c, 'o' => $o, 'u' => $u, 'p' => $r->getPrevious()->getPrevious(), 'q' => $t->getPrevious()->getCode()]);
            }

            public function shapes(#[\SensitiveParameter] $a, Throwable $e, string $s, array $m): void
            {
                Log::warning('failed: '.$e);
                Log::warning($e->getPrevious().' then '.$s.$s);
                $s .= $e;
                Log::warning('x', [$e]);
                Log::warning('x', [$s, $e->getPrevious()]);
                $this->pass($s, $e, $s);
                $m[$e] ?? [$e => 1, $s];
                $fn = static fn (array $x) => $x;
                ['a' => $a];
            }
        }
        PHP;

        $sites = SourceScan::sites($source, 'Fixture.php', self::siteAt(...));

        $this->assertSame(
            [
                'Fixture.php::reads#1' => ['by' => 'catch', 'types' => ['App\Bridge\Exceptions\ConfigException']],
                'Fixture.php::reads#2' => ['by' => 'catch', 'types' => ['Throwable']],
                'Fixture.php::reads#3' => ['by' => 'catch', 'types' => ['Throwable']],
                'Fixture.php::passed#1' => ['by' => 'param', 'types' => ['Exception']],
                'Fixture.php::passed#2' => ['by' => 'none', 'types' => []],
                'Fixture.php::typed#1' => ['by' => 'param', 'types' => ['Illuminate\Http\Client\RequestException']],
                'Fixture.php::typed#2' => ['by' => 'param', 'types' => ['Throwable']],
                'Fixture.php::typed#3' => ['by' => 'param', 'types' => ['App\Bridge\Exceptions\ConfigException']],
                'Fixture.php::typed#4' => ['by' => 'param', 'types' => ['mixed']],
                'Fixture.php::typed#5' => ['by' => 'param', 'types' => ['Illuminate\Http\Client\RequestException']],
                'Fixture.php::shapes#1' => ['by' => 'param', 'types' => ['Throwable']],
                'Fixture.php::shapes#2' => ['by' => 'param', 'types' => ['Throwable']],
                'Fixture.php::shapes#3' => ['by' => 'param', 'types' => ['Throwable']],
                'Fixture.php::shapes#4' => ['by' => 'param', 'types' => ['Throwable']],
                'Fixture.php::shapes#5' => ['by' => 'param', 'types' => ['Throwable']],
                'Fixture.php::shapes#6' => ['by' => 'param', 'types' => ['mixed']],
            ],
            $sites,
        );
        $this->assertTrue(self::excludesRequestException('App\Bridge\Exceptions\ConfigException'));
        $this->assertFalse(self::excludesRequestException('Throwable'));
        $this->assertFalse(self::excludesRequestException('Exception'));
        $this->assertFalse(self::excludesRequestException(RequestException::class));
        $this->assertFalse(self::excludesRequestException('App\Fixture\NoSuchClass'), 'an unresolvable type must fail the check');
        $this->assertTrue(self::excludesRequestException(SecretScrubber::class));
    }

    private static function excludesRequestException(string $type): bool
    {
        return (class_exists($type) || interface_exists($type)) && ! is_a(RequestException::class, $type, true);
    }

    /**
     * @param  list<array{0: int|string, 1: string}>  $tokens
     * @return array{by: 'catch'|'param'|'none', types: list<string>}|null
     */
    private static function siteAt(array $tokens, int $i, int $scopeStart): ?array
    {
        $token = $tokens[$i];
        if ($token[0] === T_STRING && in_array($token[1], ['getMessage', '__toString'], true)
            && in_array($tokens[$i - 1][0] ?? null, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            && ($tokens[$i + 1][1] ?? null) === '(') {
            $var = ($tokens[$i - 2][0] ?? null) === T_VARIABLE ? $tokens[$i - 2][1] : null;

            return self::binding($tokens, $i, $scopeStart, $var) ?? ['by' => 'none', 'types' => []];
        }

        // The operand to the RIGHT of a `=>`, a `(string)` cast, a `.` / `.=`, or an unkeyed
        // array-literal slot (`[` or `,` directly inside one).
        $right = in_array($token[0], [T_DOUBLE_ARROW, T_STRING_CAST, T_CONCAT_EQUAL], true) || $token[1] === '.'
            || (in_array($token[1], ['[', ','], true) && self::insideArrayLiteral($tokens, $i, $scopeStart));
        if ($right && ($end = self::operandEnd($tokens, $i + 1)) !== null
            && (! in_array($token[1], ['[', ','], true) || in_array($tokens[$end + 1][1] ?? null, [',', ']'], true))) {
            return self::binding($tokens, $i, $scopeStart, $tokens[$i + 1][1]);
        }

        // The operand to the LEFT of a `.`, unless a `.` / `.=` already claimed it from its right.
        if ($token[1] === '.' && ($start = self::operandStart($tokens, $i - 1)) !== null
            && ! in_array($tokens[$start - 1][1] ?? null, ['.', '.='], true)) {
            return self::binding($tokens, $i, $scopeStart, $tokens[$start][1]);
        }

        return null;
    }

    /**
     * The index of the last token of an exception OPERAND starting at $k — a variable, optionally
     * followed by `->getPrevious()` / `?->getPrevious()` calls and by nothing that reads further
     * into it — or `null`.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function operandEnd(array $tokens, int $k): ?int
    {
        if (($tokens[$k][0] ?? null) !== T_VARIABLE) {
            return null;
        }
        while (in_array($tokens[$k + 1][1] ?? null, ['->', '?->'], true) && ($tokens[$k + 2][1] ?? null) === 'getPrevious'
            && ($tokens[$k + 3][1] ?? null) === '(' && ($tokens[$k + 4][1] ?? null) === ')') {
            $k += 4;
        }

        return in_array($tokens[$k + 1][1] ?? null, ['->', '?->', '::', '[', '('], true) ? null : $k;
    }

    /**
     * The index of the variable that begins an exception OPERAND ending at $k, or `null`.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function operandStart(array $tokens, int $k): ?int
    {
        while (($tokens[$k][1] ?? null) === ')' && ($tokens[$k - 1][1] ?? null) === '(' && ($tokens[$k - 2][1] ?? null) === 'getPrevious'
            && in_array($tokens[$k - 3][1] ?? null, ['->', '?->'], true)) {
            $k -= 4;
        }

        return ($tokens[$k][0] ?? null) === T_VARIABLE && ! in_array($tokens[$k - 1][1] ?? null, ['->', '?->', '::'], true) ? $k : null;
    }

    /**
     * Whether $i (a `[` or a `,`) sits directly inside an ARRAY LITERAL — not an index, a call's
     * argument list, a `use` list or a parameter list.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function insideArrayLiteral(array $tokens, int $i, int $scopeStart): bool
    {
        $open = $i;
        if ($tokens[$i][1] === ',') {
            $depth = 0;
            for ($open = $i - 1; $open >= $scopeStart; $open--) {
                $text = $tokens[$open][1];
                if (in_array($text, [')', ']', '}'], true)) {
                    $depth++;
                } elseif (in_array($text, ['(', '[', '{'], true) || $tokens[$open][0] === T_CURLY_OPEN || $tokens[$open][0] === T_ATTRIBUTE) {
                    if ($depth-- === 0) {
                        break;
                    }
                }
            }
            if ($open < $scopeStart || $tokens[$open][1] !== '[') {
                return false;
            }
        }

        return ! in_array($tokens[$open - 1][0] ?? null, [T_VARIABLE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            && ! in_array($tokens[$open - 1][1] ?? null, [']', ')', '}'], true);
    }

    /**
     * The catch that binds $var around $i, else a `Throwable`/`Exception`-typed parameter of the
     * enclosing function; `null` when neither does.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     * @return array{by: 'catch'|'param', types: list<string>}|null
     */
    private static function binding(array $tokens, int $i, int $scopeStart, ?string $var): ?array
    {
        if ($var === null) {
            return null;
        }

        for ($j = $i; $j >= $scopeStart; $j--) {
            if ($tokens[$j][0] !== T_CATCH) {
                continue;
            }
            [$names, $k] = self::typeList($tokens, $j + 2);
            if (($tokens[$k][0] ?? null) !== T_VARIABLE || $tokens[$k][1] !== $var || ($tokens[$k + 2][1] ?? null) !== '{') {
                continue;
            }
            $depth = 0;
            for ($m = $k + 2; isset($tokens[$m]); $m++) {
                $depth += $tokens[$m][1] === '{' ? 1 : ($tokens[$m][1] === '}' ? -1 : 0);
                if ($depth === 0) {
                    break;
                }
            }
            if ($i < $m) {
                return ['by' => 'catch', 'types' => array_map(static fn (string $n): string => self::resolve($tokens, $n), $names)];
            }
        }

        if (($tokens[$scopeStart][0] ?? null) === T_FUNCTION) {
            for ($j = $scopeStart; isset($tokens[$j]) && $tokens[$j][1] !== '{' && $j < $i; $j++) {
                if ($tokens[$j][0] === T_VARIABLE && $tokens[$j][1] === $var) {
                    $types = self::throwableCapableTypes($tokens, $j);

                    return $types === [] ? null : ['by' => 'param', 'types' => $types];
                }
            }
        }

        return null;
    }

    /**
     * The declared type of the parameter whose variable is at $var, resolved — or `[]` when that
     * type cannot hold an exception (untyped included: an untyped parameter is `mixed`, and is
     * returned as such so the ruling check refuses it).
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     * @return list<string>
     */
    private static function throwableCapableTypes(array $tokens, int $var): array
    {
        $names = [];
        for ($k = $var - 1; isset($tokens[$k]) && ! in_array($tokens[$k][1], ['(', ','], true); $k--) {
            if ($tokens[$k][1] === ']') {
                // An attribute (`#[\SensitiveParameter]`) is not a type: skip back past its `#[`.
                for ($depth = 1; $depth > 0 && isset($tokens[$k - 1]); $k--) {
                    $depth += $tokens[$k - 1][1] === ']' ? 1 : (in_array($tokens[$k - 1][1], ['[', '#['], true) ? -1 : 0);
                }

                continue;
            }
            if (in_array($tokens[$k][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_CALLABLE, T_STATIC], true)) {
                $names[] = $tokens[$k][1];
            }
        }
        if ($names === []) {
            return ['mixed'];
        }

        $capable = [];
        foreach (array_reverse($names) as $name) {
            $lower = strtolower($name);
            if (in_array($lower, ['mixed', 'object'], true)) {
                $capable[] = $lower;
            } elseif (! in_array($lower, ['null', 'false', 'true', 'string', 'int', 'float', 'bool', 'array', 'callable', 'iterable', 'self', 'static', 'parent', 'void', 'never'], true)) {
                $type = self::resolve($tokens, $name);
                if (! class_exists($type) && ! interface_exists($type) || is_a($type, Throwable::class, true)) {
                    $capable[] = $type;
                }
            }
        }

        return $capable;
    }

    /**
     * @param  list<array{0: int|string, 1: string}>  $tokens
     * @return array{0: list<string>, 1: int}
     */
    private static function typeList(array $tokens, int $k): array
    {
        $names = [];
        while (isset($tokens[$k]) && $tokens[$k][0] !== T_VARIABLE && $tokens[$k][1] !== ')') {
            if ($tokens[$k][1] !== '|') {
                $names[] = $tokens[$k][1];
            }
            $k++;
        }

        return [$names, $k];
    }

    /**
     * A class name as written in the file, resolved through its `namespace` and top-level `use`.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function resolve(array $tokens, string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }

        $namespace = '';
        $imports = [];
        foreach ($tokens as $n => $token) {
            if (in_array($token[0], [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM], true)) {
                break;
            }
            if ($token[0] === T_NAMESPACE) {
                $namespace = $tokens[$n + 1][1];
            }
            if ($token[0] === T_USE) {
                $fqcn = $tokens[$n + 1][1];
                $alias = ($tokens[$n + 2][0] ?? null) === T_AS ? $tokens[$n + 3][1] : substr((string) strrchr('\\'.$fqcn, '\\'), 1);
                $imports[$alias] = $fqcn;
            }
        }

        $head = explode('\\', $name)[0];
        if (isset($imports[$head])) {
            return $imports[$head].substr($name, strlen($head));
        }

        return $namespace === '' ? $name : $namespace.'\\'.$name;
    }
}
