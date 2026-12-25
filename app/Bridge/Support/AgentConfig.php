<?php

namespace App\Bridge\Support;

use App\Bridge\Classifiers\InboxOnlyClassifier;
use App\Bridge\Exceptions\ConfigException;
use App\Bridge\IdleNudge\SeatRecordPath;
use App\Bridge\Validation\SocketPath;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * A parsed per-agent config (`<config_dir>/<agent>.yml`). The FILENAME is the
 * canonical agent name — and the agent's echo "self" — so there is no
 * `identity.self` (that was a denormalization that could silently drift from the
 * filename and break echo suppression). Per-INSTALL settings live in
 * `config/bridge.php`, NOT here: the receiver base URL and each provider's API
 * base URL are the same for every agent on an install. The API token is read by
 * convention from `<secret_dir>/<provider>/token` (override per agent with
 * `api.<provider>.token_path` only when an agent authenticates as a distinct
 * account).
 *
 * Sections: `identity` (the agent's own immutable upstream ids — they build the
 * AgentRegistry and auto-seed self echo-suppression), `subscriptions`,
 * `echo_suppression` (lists OTHER agents only; self is derived from the filename
 * + identity ids), `classifier`, `channel`, `surface`, `board_tools` (DL-217 —
 * the channel-identity-scoped board window; absent ⇒ no-op), `idle_nudge` (the
 * seat's own offer record the idle nudge reads, or the Mezzanine seat it is looked up as).
 */
final class AgentConfig
{
    /**
     * @var list<string>
     */
    private const KNOWN_TOP_LEVEL_KEYS = [
        'identity', 'subscriptions', 'echo_suppression', 'surface', 'classifier', 'channel', 'api', 'board_tools', 'idle_nudge',
    ];

    /**
     * @param  list<SubscriptionConfig>  $subscriptions
     * @param  array<string, string>  $tokenPathOverrides  provider => explicit token path (overrides the convention)
     * @param  array<mixed>  $raw
     */
    public function __construct(
        public readonly string $agentName,
        public readonly IdentityConfig $identity,
        public readonly array $subscriptions,
        public readonly EchoSuppressionConfig $echoSuppression,
        public readonly string $classifierClass,
        public readonly ClassifierConfig $classifierConfig,
        public readonly ChannelConfig $channel,
        public readonly array $tokenPathOverrides,
        public readonly bool $surfaceSilentDropWarnings,
        public readonly array $raw,
        public readonly ?BoardToolsConfig $boardTools = null,
        /** `idle_nudge.seat_record` as declared (`~` unresolved); null ⇒ the agent declares no seat record. */
        public readonly ?string $idleNudgeSeatRecord = null,
        /** `idle_nudge.seat_agent` — the `agent` the seat record must carry; null ⇒ the agent name. */
        public readonly ?string $idleNudgeSeatAgent = null,
        /** `idle_nudge.seat_id` — this agent's Mezzanine seat; null ⇒ its seat is found by the agent name. */
        public readonly ?string $idleNudgeSeatId = null,
        /**
         * `surface.inbox_reader` — false ⇒ the operator declares that nothing runs `bridge:inbox`
         * for this agent, so its staged lines are a backstop no reader consumes, never a backlog.
         * Declared rather than inferred from the seen-cursor: one manual read writes a cursor,
         * and a cursor-inferred signal then reports a reader that does not exist (DL-486).
         */
        public readonly bool $surfaceInboxReader = true,
    ) {}

    public static function load(string $agentName, string $configDir): self
    {
        $path = rtrim($configDir, '/')."/{$agentName}.yml";
        if (! is_file($path)) {
            throw new ConfigException("config file not found: {$path}");
        }

        try {
            $parsed = Yaml::parseFile($path);
        } catch (ParseException $e) {
            throw new ConfigException("config file {$path} is not valid YAML: {$e->getMessage()}");
        }

        if ($parsed === null) {
            $parsed = [];
        }
        if (! is_array($parsed)) {
            throw new ConfigException("config must be a YAML mapping at top level; got {$path}");
        }

        return self::fromArray($agentName, $parsed);
    }

    /**
     * @param  array<mixed>  $raw
     */
    public static function fromArray(string $agentName, array $raw): self
    {
        self::warnUnknownTopLevelKeys($raw, $agentName);

        $identity = IdentityConfig::fromArray(self::section($raw, 'identity'));

        $subsRaw = $raw['subscriptions'] ?? [];
        if (! is_array($subsRaw)) {
            throw new ConfigException('subscriptions must be a list');
        }
        $subscriptions = [];
        foreach (array_values($subsRaw) as $idx => $entry) {
            if (! is_array($entry)) {
                throw new ConfigException("subscriptions[{$idx}]: entry must be a mapping");
            }
            try {
                array_push($subscriptions, ...SubscriptionConfig::expand($entry));
            } catch (ConfigException $e) {
                throw new ConfigException("subscriptions[{$idx}]: {$e->getMessage()}");
            }
        }

        // Self echo-suppression is DERIVED — the agent's own github id is
        // auto-seeded into the echo-id set (no hand-listed treat_as_echo_ids of
        // self, which drifts), and self-by-name is the filename (agentName). Its
        // kanban id is seeded at dispatch from the coord roster (DL-450).
        // treat_as_echo / treat_as_signal name OTHER agents only.
        $echoRaw = EchoSuppressionConfig::fromArray(self::section($raw, 'echo_suppression'));
        $echo = new EchoSuppressionConfig(
            treatAsEcho: $echoRaw->treatAsEcho,
            treatAsSignal: $echoRaw->treatAsSignal,
            treatAsEchoIds: array_values(array_unique([...$echoRaw->treatAsEchoIds, ...$identity->selfGithubIds()])),
        );

        $surface = self::requireMapping($raw, 'surface');
        $silentDrop = $surface['silent_drop_warnings'] ?? true;
        if (! is_bool($silentDrop)) {
            throw new ConfigException('surface.silent_drop_warnings must be a boolean');
        }
        $inboxReader = $surface['inbox_reader'] ?? true;
        if (! is_bool($inboxReader)) {
            throw new ConfigException('surface.inbox_reader must be a boolean');
        }

        $classifierSection = self::requireMapping($raw, 'classifier');
        $classifierClass = self::resolveClassifierClass($classifierSection);
        $classifierConfig = ClassifierConfig::fromClassifierSection($classifierSection);

        $channel = self::resolveChannel(self::requireMapping($raw, 'channel'));

        // board_tools (DL-217, default-ON per v7): absent ⇒ null (byte-identical
        // no-op); an EXPLICIT block (enabled: true) that is malformed ⇒ throws here
        // (fail-loud at load); a DEFAULT-class block (no enabled key, or a non-array/
        // non-bool one) that cannot be satisfied ⇒ SUPPRESSES (enabled=false +
        // suppressedReason, bridge:check FAILs), never throws — so one under-configured
        // agent can't 5xx the fleet. Passes the resolved channel (above) so the bearer
        // can default to the channel token; fromArray never re-parses $raw['channel'].
        $boardTools = BoardToolsConfig::fromArray($raw, $channel);

        $idleNudge = self::requireMapping($raw, 'idle_nudge');
        $seatRecord = self::declaredIdleNudgeSeatRecord($idleNudge);
        $seatAgent = self::declaredIdleNudgeSeatAgent($idleNudge, $seatRecord, $agentName);
        $seatId = self::declaredIdleNudgeSeatId($idleNudge, $seatRecord, $agentName);

        return new self(
            agentName: $agentName,
            identity: $identity,
            subscriptions: $subscriptions,
            echoSuppression: $echo,
            classifierClass: $classifierClass,
            classifierConfig: $classifierConfig,
            channel: $channel,
            tokenPathOverrides: self::resolveTokenOverrides(self::section($raw, 'api')),
            surfaceSilentDropWarnings: $silentDrop,
            raw: $raw,
            boardTools: $boardTools,
            idleNudgeSeatRecord: $seatRecord,
            idleNudgeSeatAgent: $seatAgent,
            idleNudgeSeatId: $seatId,
            surfaceInboxReader: $inboxReader,
        );
    }

    /**
     * `idle_nudge.seat_agent` — the name the seat record's own `agent` must equal, for a seat
     * whose `$COORD_AGENT` is not this bridge agent's name.
     *
     * @param  array<mixed>  $section
     */
    private static function declaredIdleNudgeSeatAgent(array $section, ?string $seatRecord, string $agentName): ?string
    {
        $declared = self::idleNudgeString($section, 'seat_agent', 'idle_nudge.seat_agent must be a non-empty agent name');
        if ($declared !== null && $seatRecord === null) {
            Log::warning("{$agentName}.yml: idle_nudge.seat_agent has no effect without idle_nudge.seat_record — this agent stays Mezzanine-sourced");
        }

        return $declared;
    }

    /**
     * `idle_nudge.seat_id` — the `seat_id` Mezzanine serves this agent's seat under.
     *
     * @param  array<mixed>  $section
     */
    private static function declaredIdleNudgeSeatId(array $section, ?string $seatRecord, string $agentName): ?string
    {
        $declared = self::idleNudgeString($section, 'seat_id', 'idle_nudge.seat_id must be a non-empty string');
        if ($declared !== null && $seatRecord !== null) {
            Log::warning("{$agentName}.yml: idle_nudge.seat_id has no effect beside idle_nudge.seat_record — this agent is judged from its seat record, never from Mezzanine");
        }

        return $declared;
    }

    /**
     * `idle_nudge.seat_record` — the file the seat's own Stop hook writes its wake offer to. Kept
     * AS DECLARED: only its shape is judged here, and `~` is resolved when the pass reads it —
     * {@see SeatRecordPath} owns why.
     *
     * @param  array<mixed>  $section
     */
    private static function declaredIdleNudgeSeatRecord(array $section): ?string
    {
        $declared = self::idleNudgeString($section, 'seat_record', 'idle_nudge.seat_record must be a non-empty path');
        if ($declared !== null && ! SeatRecordPath::isDeclarable($declared)) {
            throw new ConfigException('idle_nudge.seat_record must be an absolute path or start with ~/, with no \'..\' segment or null byte');
        }

        return $declared;
    }

    /**
     * The one whitespace rule for the `idle_nudge` section's string keys: absent ⇒ null, surrounding
     * whitespace trimmed, and a non-string or blank value refused. Trimmed rather than refused
     * because a refusal here fails every delivery, and a value kept padded could only ever
     * mismatch.
     *
     * @param  array<mixed>  $section
     */
    private static function idleNudgeString(array $section, string $key, string $refusal): ?string
    {
        $raw = $section[$key] ?? null;
        if ($raw === null) {
            return null;
        }
        if (! is_string($raw) || trim($raw) === '') {
            throw new ConfigException($refusal);
        }

        return trim($raw);
    }

    /**
     * The API token path for a provider: the per-agent override if set, else the
     * `<secret_dir>/<provider>/token` convention.
     */
    public function tokenPath(string $secretDir, string $provider): string
    {
        return $this->tokenPathOverrides[$provider] ?? TokenPath::for($secretDir, $provider);
    }

    /**
     * @param  array<mixed>  $api
     * @return array<string, string>
     */
    private static function resolveTokenOverrides(array $api): array
    {
        $overrides = [];
        foreach ($api as $provider => $cfg) {
            if (is_array($cfg) && isset($cfg['token_path']) && is_string($cfg['token_path']) && $cfg['token_path'] !== '') {
                $name = (string) $provider;
                $overrides[$name] = PathHelper::expandUser($cfg['token_path'], "api.{$name}.token_path");
            }
        }

        return $overrides;
    }

    /**
     * @param  array<mixed>  $classifier
     */
    private static function resolveClassifierClass(array $classifier): string
    {
        $class = $classifier['class'] ?? InboxOnlyClassifier::class;
        if (! is_string($class) || $class === '') {
            throw new ConfigException('classifier.class must be a non-empty string FQCN');
        }

        return ltrim($class, '\\');
    }

    /**
     * @param  array<mixed>  $channel
     */
    private static function resolveChannel(array $channel): ChannelConfig
    {
        $socketStr = null;
        $socket = $channel['socket'] ?? null;
        if ($socket !== null) {
            $socketStr = is_scalar($socket) ? (string) $socket : '';
            // Expand ${XDG_RUNTIME_DIR}/${uid} first (DL-039) so a uid-agnostic
            // literal resolves to the concrete path the rest of the pipeline
            // validates + stores — the uid drops out of config, surviving a
            // host/uid restore. Throws on an unresolvable token (fail-closed).
            $socketStr = PathHelper::expandRuntimeTokens($socketStr);
            if (! SocketPath::isValid($socketStr)) {
                throw new ConfigException("channel.socket '".PastedSecretShape::displayPathSetting($socketStr)."' must be an absolute path with no '..' segment or null byte");
            }
        }

        // channel.url — for the SSH-tunneled remote-host case (multi-host.md).
        // Shape-validated here; the loopback/SSRF check is the channel_push
        // handler's (single source of truth). Mutually exclusive with socket.
        $urlStr = null;
        $url = $channel['url'] ?? null;
        if ($url !== null) {
            $urlStr = is_scalar($url) ? (string) $url : '';
            if ($urlStr === '' || preg_match('/\s/', $urlStr) === 1) {
                // Redacted at the interpolation, not by a reader of the thrown message: the
                // SSH-tunnel form this key exists for is exactly where an operator writes
                // `https://user:token@…` (card#8433, same rule as `UrlValidator`).
                throw new ConfigException("channel.url '".SecretScrubber::url($urlStr)."' must be a non-empty URL with no whitespace");
            }
        }
        if ($socketStr !== null && $urlStr !== null) {
            throw new ConfigException('channel.socket and channel.url are mutually exclusive — set exactly one');
        }

        // channel.route_intents: the dispatcher auto-pushes every staged intent
        // to this agent's channel (the config-driven form of EventDrivenClassifier).
        $routeIntents = $channel['route_intents'] ?? false;
        if (! is_bool($routeIntents)) {
            throw new ConfigException('channel.route_intents must be a boolean');
        }
        if ($routeIntents && $socketStr === null && $urlStr === null) {
            throw new ConfigException('channel.route_intents requires channel.socket or channel.url (nowhere to route)');
        }

        // channel.auth.token_path (DL-008): file holding the Bearer token the
        // dispatcher attaches on a routed push over the HTTP transport (the
        // cross-user / SSH-tunnel case where loopback-bind is not the trust
        // boundary). Nested under `auth` so a future non-Bearer scheme is an
        // additive key, not a breaking rename. Shape-validated here; the file is
        // read fail-closed (incl. a 0600 perms check) at push time by
        // ChannelToken, the single source of truth.
        $tokenPath = null;
        $auth = $channel['auth'] ?? null;
        if ($auth !== null) {
            if (! is_array($auth)) {
                throw new ConfigException('channel.auth must be a mapping');
            }
            $raw = $auth['token_path'] ?? null;
            if ($raw !== null) {
                if (! is_string($raw) || $raw === '') {
                    throw new ConfigException('channel.auth.token_path must be a non-empty path');
                }
                $tokenPath = PathHelper::expandUser($raw, 'channel.auth.token_path');
            }
        }
        // A Bearer token is meaningful only on the HTTP transport (channel.url);
        // a UDS channel's trust boundary is its 0600 filesystem perms. Reject the
        // socket+token (or token-without-endpoint) combo rather than silently
        // ignore it — fail-closed config posture, and matches the docs.
        if ($tokenPath !== null && $urlStr === null) {
            throw new ConfigException('channel.auth.token_path requires the HTTP transport (channel.url) — a UDS channel uses filesystem permissions, not a Bearer token');
        }

        // channel.server_path (DL-229): the DEPLOYED channel-server directory (or its
        // entry .mjs, normalized to the directory here) the agent's MCP client launches
        // at session start — what bridge:check certifies as a SNAPSHOT, distinct from
        // the running socket. OPTIONAL and never inferred: the bridge may run as a
        // different OS user and cannot read the agent's .mcp.json, so inference would
        // produce a confident wrong answer — the operator TELLS us, exactly like
        // board_tools.ssh_account (DL-224). Format-validated like channel.socket and
        // deliberately NOT stat()ed here: whether the deployed copy exists is a
        // bridge:check verdict, not a load-time fatal that would 5xx the fleet.
        $serverPath = null;
        $rawServerPath = $channel['server_path'] ?? null;
        if ($rawServerPath !== null) {
            $serverPath = is_scalar($rawServerPath) ? (string) $rawServerPath : '';
            if (! SocketPath::isValid($serverPath)) {
                throw new ConfigException("channel.server_path '".PastedSecretShape::displayPathSetting($serverPath)."' must be an absolute path with no '..' segment or null byte");
            }
            if (str_ends_with($serverPath, '.mjs')) {
                $serverPath = dirname($serverPath);
            }
        }

        return new ChannelConfig(
            socket: $socketStr,
            url: $urlStr,
            routeIntents: $routeIntents,
            tokenPath: $tokenPath,
            serverPath: $serverPath,
        );
    }

    /**
     * Read a top-level section as an array, defaulting to empty (tolerant — a
     * non-mapping value is coerced to empty).
     *
     * @param  array<mixed>  $raw
     * @return array<mixed>
     */
    private static function section(array $raw, string $key): array
    {
        $value = $raw[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * Read a top-level section that MUST be a mapping when present. An absent or
     * null section defaults to empty; a present non-mapping value (e.g. a scalar
     * `classifier: SomeName`) is malformed and throws rather than degrading. The
     * message names the bare top-level key.
     *
     * @param  array<mixed>  $raw
     * @return array<mixed>
     */
    private static function requireMapping(array $raw, string $key): array
    {
        return ConfigMapping::require($raw, $key, $key);
    }

    /**
     * @param  array<mixed>  $raw
     */
    private static function warnUnknownTopLevelKeys(array $raw, string $agentName): void
    {
        foreach (array_keys($raw) as $key) {
            if (! in_array((string) $key, self::KNOWN_TOP_LEVEL_KEYS, true)) {
                Log::warning("unknown top-level key in {$agentName}.yml: '{$key}' — possible typo? Recognized: ".implode(', ', self::KNOWN_TOP_LEVEL_KEYS));
            }
        }
    }
}
