<?php

namespace Tests\Support\CheckGolden;

use App\Bridge\Tools\CallProvenance;
use App\Bridge\Tools\SshProbeEnvironment;

/** Board tools over ssh: the key line of the agent, the default transport, and the live probe. */
final class SshFixtures
{
    private const EXPLICIT = "  transport: ssh\n";

    /** No `transport:` line, which means ssh, and which the command advises about. */
    private const BY_DEFAULT = '';

    /** A forced command that denies a terminal and forwarding. */
    private const GOOD_PINNED_LINE = 'command="php artisan bridge:tools-call --agent=prod-agent",restrict ssh-ed25519 AAAA prod-agent';

    /** @return list<GoldenFixture> */
    public static function all(): array
    {
        return [...self::pinnedLine(), ...self::defaultTransport(), ...self::liveProbe()];
    }

    /** @return list<GoldenFixture> */
    private static function pinnedLine(): array
    {
        return [
            new GoldenFixture(
                'board-tools-ssh-pinned-line',
                fn (GoldenInstall $i) => self::pinnedInstall($i),
                subjects: ['board_tools ssh: the pinned line for agent prod-agent forces bridge:tools-call'],
            ),
            // The same install after a call through ssh. The line claims more than the one of
            // `board-tools-client-half-wired` at the same severity, so its limits are subjects too.
            new GoldenFixture(
                'board-tools-client-half-ssh-proven',
                function (GoldenInstall $i): void {
                    self::pinnedInstall($i);
                    BoardToolsFixtures::recordCall(['transport' => 'ssh', 'call_provenance' => CallProvenance::Sshd]);
                },
                subjects: [
                    'client half REPORTED THROUGH THE SSH DOOR',
                    'DOES NOT NAME THE CALLER',
                    'EVERY hand-run FROM A TERMINAL',
                    'TWO THINGS IT DOES NOT RULE OUT',
                ],
            ),
            // Without a token the board cannot be read, and the key line is judged all the same.
            new GoldenFixture(
                'board-tools-client-unavailable',
                function (GoldenInstall $i): void {
                    self::pinnedInstall($i);
                    unlink($i->path('kanban/writeback-token'));
                },
                subjects: [
                    'the kanban writeback client is unavailable, so every board tool will fail at call time',
                    'board_tools ssh: the pinned line for agent prod-agent forces bridge:tools-call',
                ],
            ),
        ];
    }

    /**
     * An `authorized_keys` file that could not be read, and one that is not there. Each must show its
     * own sentence and not the other's: a run as root answers FAIL for a file that is not there, so an
     * unreadable one must never count as absent.
     *
     * @return list<GoldenFixture>
     */
    private static function defaultTransport(): array
    {
        return [
            new GoldenFixture(
                'board-tools-ssh-default-transport-advisory',
                fn (GoldenInstall $i) => self::install($i, self::BY_DEFAULT, new GoldenSshEnvironment),
                subjects: [
                    'could not read /home/bridge/.ssh/authorized_keys (assumed default',
                    'is on ssh by the v0.68.0 default',
                ],
                absent: ['no authorized_keys line forces'],
            ),
            new GoldenFixture(
                'board-tools-ssh-keys-file-absent',
                fn (GoldenInstall $i) => self::install($i, self::BY_DEFAULT, new GoldenSshEnvironment(
                    absentPaths: ['/home/bridge/.ssh/authorized_keys'],
                )),
                subjects: [
                    'no authorized_keys line forces bridge:tools-call --agent=prod-agent at /home/bridge/.ssh/authorized_keys (assumed default',
                    'is on ssh by the v0.68.0 default',
                ],
                absent: ['could not read'],
            ),
        ];
    }

    /** @return list<GoldenFixture> */
    private static function liveProbe(): array
    {
        $probe = ['args' => ['--probe-tools-ssh' => 'bridge@host-a']];

        return [
            // The answer has the form a current seat sends, with `configured_board_id`. An older form
            // would test the fallback for old seats instead.
            new GoldenFixture(
                'board-tools-ssh-live-probe',
                function (GoldenInstall $i) use ($probe): array {
                    self::install($i, self::EXPLICIT, new GoldenSshEnvironment(
                        authorizedKeys: self::GOOD_PINNED_LINE,
                        roundTrip: ['exit' => 0, 'stdout' => '{"ok":true,"result":{"board_id":null,"board_observed":false,"configured_board_id":10,"swimlane_id":4}}', 'stderr' => ''],
                    ));

                    return $probe;
                },
                subjects: ['board_my_cards ok; window scoped to board 10 / swimlane 4'],
            ),
            // The ssh twin of `probe-tools-with-no-enabled-agent`.
            new GoldenFixture(
                'probe-tools-ssh-with-no-ssh-agent',
                function (GoldenInstall $i) use ($probe): array {
                    $i->bootWithKanbanAgent();
                    self::bind(new GoldenSshEnvironment);

                    return $probe;
                },
                subjects: ['--probe-tools-ssh was given but no agent has an enabled ssh-transport board_tools block'],
            ),
        ];
    }

    private static function pinnedInstall(GoldenInstall $i): void
    {
        self::install($i, self::EXPLICIT, new GoldenSshEnvironment(authorizedKeys: self::GOOD_PINNED_LINE));
    }

    private static function install(GoldenInstall $i, string $transport, GoldenSshEnvironment $host): void
    {
        BoardToolsFixtures::install($i, $transport);
        self::bind($host);
    }

    private static function bind(GoldenSshEnvironment $host): void
    {
        app()->instance(SshProbeEnvironment::class, $host);
    }
}
