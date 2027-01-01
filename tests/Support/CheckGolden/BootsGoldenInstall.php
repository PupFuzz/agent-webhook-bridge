<?php

namespace Tests\Support\CheckGolden;

use App\Bridge\Retention\RetentionStoreProbe;
use App\Bridge\Support\ChannelProbeEnvironment;

/**
 * Stand up a throwaway `bridge:check` install with the FULL pin set applied, in the one
 * order that works.
 *
 * WHY THIS IS A SHARED PRIMITIVE AND NOT A PER-TEST SEQUENCE. The pins are not a
 * checklist a test can be trusted to reproduce: they are the variables {@see PinnedHost}
 * enumerates plus the seams bound here, and a test that copies the sequence and drops ONE
 * of them does not fail — it silently answers for the box it ran on. One boot site is what
 * makes "every pin, every run" a property of the code rather than of the author's memory.
 *
 * THE ORDER IS LOAD-BEARING, and each step is here rather than in the caller for a
 * reason the caller cannot see:
 *   - the channel and retention-store seams are bound BEFORE the builder runs, so a
 *     fixture that ever wants a live endpoint, or a different store shape, overrides one
 *     deliberately instead of inheriting the box;
 *   - {@see PinnedHost::resetAmbientState()} runs BEFORE the builder too, because a
 *     fixture that WANTS ambient cache state sets it in the builder and a reset after
 *     that erases it;
 *   - {@see PinnedHost::apply()} runs AFTER, because the builder is what decides two of
 *     its arguments.
 *
 * The builder OWNS calling {@see GoldenInstall::boot()} — the `bridge.*` baseline is a
 * fixture's own declaration, and a fixture that overrides a key must be able to do it
 * after the baseline lands. It may return the spec array to pass `fpm` / `coordConfig` /
 * `args` back; returning nothing takes the defaults.
 */
trait BootsGoldenInstall
{
    protected GoldenInstall $install;

    protected PinnedHost $host;

    /**
     * @param  callable(GoldenInstall): mixed  $build  the install shape; returns the spec
     *                                                 array (or nothing, for the defaults)
     * @param  bool  $perturb  set every pinned variable HOSTILE first — for the immunity
     *                         control only, which has nothing to be immune to without it
     * @return array{args: array<string, mixed>, fpm: bool, coordConfig: string|null}
     */
    protected function bootGoldenInstall(string $name, callable $build, bool $perturb = false): array
    {
        // TEAR THE PREVIOUS ONE DOWN FIRST, so a nested boot is unrepresentable rather than
        // something each test has to remember. {@see PinnedHost} snapshots the ambient values
        // once per host, in `perturbAmbient()` or `apply()` and not in its constructor, so a
        // second boot inside one test method — several callers walk a list of shapes —
        // reaches `apply()` while the first host is
        // still applied and saves the PINNED `PATH` as if it were ambient. `tearDown()` then
        // "restores" the process to a fixture bin dir that no longer exists, and every later
        // test in the process that shells out runs with it.
        $this->tearDownGoldenInstall();

        $this->install = new GoldenInstall($name);
        $this->host = new PinnedHost($this->install->path());

        $this->app->instance(ChannelProbeEnvironment::class, new GoldenChannelEnvironment);
        $this->app->instance(RetentionStoreProbe::class, GoldenRetentionStore::loaded());
        $this->host->resetAmbientState();
        if ($perturb) {
            $this->host->perturbAmbient();
        }

        $spec = $build($this->install);
        $spec = (is_array($spec) ? $spec : []) + ['args' => [], 'fpm' => false, 'coordConfig' => null];
        $this->host->apply(fpmPresent: $spec['fpm'], coordConfig: $spec['coordConfig']);

        return $spec;
    }

    /**
     * Restore the host and delete the install. Safe to call when neither exists: a test
     * that only READS golden files never boots one, and an un-restored PATH would leak
     * into every later test in the process.
     */
    protected function tearDownGoldenInstall(): void
    {
        if (isset($this->host)) {
            $this->host->restore();
        }
        if (isset($this->install)) {
            $this->install->destroy();
        }
        unset($this->host, $this->install);
    }
}
