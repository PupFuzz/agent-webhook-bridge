<?php

namespace App\Bridge\Handlers;

use App\Bridge\Contracts\Handler;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Exceptions\HandlerException;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\BridgePaths;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\PathHelper;

/**
 * Fire-and-forget a detached child process for payload['cmd'] (an argv list),
 * the escape hatch for slow external reactions (board syncs, regen scripts).
 * The synchronous request must not block on it.
 *
 * SECURITY (DL-011): this is the highest-blast-radius handler (RCE as the
 * install user). It is opt-in (HandlerRegistry only registers it when
 * config('bridge.spawn.enabled')), and the program it runs — cmd[0] — must be
 * one of config('bridge.spawn.allowlist') (absolute paths). "cmd is operator-
 * authored" is a convention, not an invariant: a passthrough custom classifier
 * could hand an attacker the argv, so which program runs is constrained to an
 * explicit list, not trusted by source. The same classifier fills `env` and
 * `log_path`: a name like BASH_ENV or LD_PRELOAD makes an allowlisted program run
 * other code, and a log is appended to any file the install user can write. So an
 * env name must be one of config('bridge.spawn.env_allowlist'), and the log is
 * always a file in {@see self::logDir()}.
 *
 * Execution is SHELL-FREE: proc_open with an argv array execs directly (no
 * `/bin/sh -c`, so no metacharacter surface at all — escapeshellarg only ever
 * stopped breakout *within* a shell we no longer invoke). `setsid -f` puts the
 * child in a new session and forks it into the background, so it outlives the
 * FPM request and proc_open's immediate child returns at once. cwd + env are
 * proc_open parameters, not a `cd … && env …` shell prefix.
 *
 * Payload: cmd (required, list<string>; cmd[0] must be allowlisted), log_path
 * (optional, a file directly in {@see self::logDir()}), env (optional
 * map<string,scalar> of allowlisted names, merged over the inherited env), cwd (optional).
 */
final class SpawnDetachedHandler implements Handler
{
    public function handle(ReactionTarget $target, AgentConfig $agent): void
    {
        $payload = $target->payload;

        $cmd = $payload['cmd'] ?? null;
        if (! is_array($cmd) || $cmd === []) {
            throw new HandlerException('spawn_detached: payload.cmd must be a non-empty list');
        }
        foreach ($cmd as $arg) {
            if (! is_string($arg)) {
                throw new HandlerException('spawn_detached: payload.cmd entries must all be strings');
            }
        }
        /** @var list<string> $cmd */
        $cmd = array_values($cmd);

        // Allowlist gate: the program (cmd[0]) must be an operator-configured
        // absolute path. An empty/unset allowlist rejects everything.
        $allowlist = config('bridge.spawn.allowlist');
        $allowlist = is_array($allowlist) ? $allowlist : [];
        if (! in_array($cmd[0], $allowlist, true)) {
            throw new HandlerException(sprintf(
                'spawn_detached: program "%s" is not in bridge.spawn.allowlist (set BRIDGE_SPAWN_ALLOWLIST to its absolute path)',
                $cmd[0],
            ));
        }

        $logPath = $this->logPath($payload['log_path'] ?? null, $target->targetId);

        $cwdRaw = $payload['cwd'] ?? null;
        $cwd = is_string($cwdRaw) && $cwdRaw !== '' ? $cwdRaw : null;

        $procEnv = null;
        $env = $payload['env'] ?? null;
        if (is_array($env) && $env !== []) {
            $procEnv = $this->inheritedEnv();
            $envAllowlist = config('bridge.spawn.env_allowlist');
            $envAllowlist = is_array($envAllowlist) ? $envAllowlist : [];
            foreach ($env as $key => $value) {
                if (is_string($key) && is_scalar($value)) {
                    if (! in_array($key, $envAllowlist, true)) {
                        throw new HandlerException(sprintf(
                            'spawn_detached: env name "%s" is not in bridge.spawn.env_allowlist (add it to BRIDGE_SPAWN_ENV_ALLOWLIST)',
                            $key,
                        ));
                    }
                    $procEnv[$key] = (string) $value;
                }
            }
        }

        BridgePaths::ensureDir(self::logDir());
        BridgePaths::writeFile(
            $logPath,
            "\n=== ".microtime(true).' spawn target_id='.$target->targetId." ===\n",
            FILE_APPEND | LOCK_EX,
        );

        // `setsid -f` (util-linux) detaches the child; proc_open with the argv
        // ARRAY execs it directly — no shell anywhere on the path. setsid is
        // resolved to an ABSOLUTE path (resolveSetsid) so a payload-supplied env
        // PATH can't redirect WHICH setsid binary runs — that would sidestep the
        // cmd[0] absolute-path allowlist, since the launcher execs cmd.
        $argv = array_merge([$this->resolveSetsid(), '-f'], $cmd);
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $logPath, 'a'],
            2 => ['file', $logPath, 'a'],
        ];
        $proc = @proc_open($argv, $descriptors, $pipes, $cwd, $procEnv);
        if (! is_resource($proc)) {
            throw new HandlerException('spawn_detached: proc_open failed for '.$cmd[0]);
        }
        proc_close($proc);   // setsid -f has already forked + detached → returns at once
    }

    /**
     * A directory of its own, because the state directory beside it holds the inbox and the
     * seen-cursors, which a log line would corrupt.
     */
    private static function logDir(): string
    {
        return BridgePaths::stateDir().'/spawn';
    }

    private function logPath(mixed $declared, string $targetId): string
    {
        if (! is_string($declared) || $declared === '') {
            return self::logDir().'/'.PathHelper::sanitizeSegment($targetId).'.log';
        }
        $name = basename($declared);
        if ($declared !== self::logDir()."/{$name}" || in_array($name, ['', '.', '..'], true) || str_contains($name, "\0")) {
            throw new HandlerException('spawn_detached: payload.log_path must name a file directly in '.self::logDir());
        }

        return $declared;
    }

    /**
     * Resolve the `setsid` launcher to an ABSOLUTE path. The launcher itself must
     * not be PATH-resolved: it execs the (already absolute, allowlisted) cmd, so a
     * caller who could redirect `setsid` via a payload env PATH would run an
     * arbitrary binary before the allowlist ever applied. Operator-overridable via
     * BRIDGE_SPAWN_SETSID_PATH; fail-closed (HandlerException) if none is found.
     */
    private function resolveSetsid(): string
    {
        $configured = config('bridge.spawn.setsid_path');
        $candidates = is_string($configured) && $configured !== ''
            ? [$configured]
            : ['/usr/bin/setsid', '/bin/setsid'];
        foreach ($candidates as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }
        throw new HandlerException(
            'spawn_detached: setsid not found ('.implode(' / ', array_map(PastedSecretShape::displayPathSetting(...), $candidates)).
            '); set BRIDGE_SPAWN_SETSID_PATH to its absolute path'
        );
    }

    /**
     * The current environment as a name=>value map, so a payload `env` merges
     * OVER the inherited environment (proc_open's $env replaces wholesale when
     * non-null).
     *
     * @return array<string, string>
     */
    private function inheritedEnv(): array
    {
        return getenv();   // no-arg form returns the full name=>value map
    }
}
