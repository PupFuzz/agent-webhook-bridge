<?php

namespace Tests\Support\CheckGolden;

/** The baseline install, and the settings that hold for the whole install. */
final class InstallFixtures
{
    /** @return list<GoldenFixture> */
    public static function all(): array
    {
        return [...self::baseline(), ...self::settings()];
    }

    /** @return list<GoldenFixture> */
    private static function baseline(): array
    {
        return [
            // The smallest install that exits 0. Every other fixture is this plus one thing.
            new GoldenFixture(
                'minimal',
                fn (GoldenInstall $i) => $i->bootWithKanbanAgent(),
                subjects: ['exit: 0', 'agent config ok: prod-agent'],
            ),
            // `minimal` on a host that has a php-fpm binary on PATH: the pair shows that the pin of
            // PATH decides the retention lines, which nearly every install prints.
            new GoldenFixture(
                'minimal-fpm-present',
                function (GoldenInstall $i): array {
                    $i->bootWithKanbanAgent();

                    return ['fpm' => true];
                },
                // The whole line: a prefix of it is also true when only one of the two legs is on.
                subjects: ['retention: on (delete >30d + null payloads >7d, every 86400s, 500 rows/pass)'],
                absent: ['no fastcgi_finish_request()'],
            ),
        ];
    }

    /** @return list<GoldenFixture> */
    private static function settings(): array
    {
        return [
            new GoldenFixture(
                'config-dir-missing',
                function (GoldenInstall $i): void {
                    $i->boot();
                    config(['bridge.config_dir' => $i->path('does-not-exist')]);
                },
                subjects: ['config dir is not usable:'],
            ),
            new GoldenFixture(
                'secret-dir-unset',
                function (GoldenInstall $i): void {
                    $i->bootWithKanbanAgent();
                    config(['bridge.secret_dir' => null]);
                },
                subjects: ['bridge.secret_dir (BRIDGE_SECRET_DIR) is not set or not absolute'],
            ),
            new GoldenFixture(
                'provider-without-adapter',
                function (GoldenInstall $i): void {
                    $i->bootWithKanbanAgent();
                    config(['bridge.providers.gitlab' => ['api_base_url' => 'https://gitlab.example.com/api/v4']]);
                },
                subjects: ['bridge.providers.gitlab is configured but has no adapter'],
            ),
            new GoldenFixture(
                'bad-receiver-url',
                function (GoldenInstall $i): void {
                    $i->bootWithKanbanAgent();
                    config(['bridge.receiver_base_url' => 'not-a-url']);
                },
                subjects: ["bridge.receiver_base_url 'not-a-url' must use http or https"],
            ),
            // A well-formed URL, so it passes the syntax check that refuses `bad-receiver-url`, but it
            // leaves out the receiver path that `BRIDGE_RECEIVER_BASE_URL` must end in.
            new GoldenFixture(
                'receiver-url-unreachable',
                function (GoldenInstall $i): void {
                    $i->bootWithKanbanAgent();
                    config(['bridge.receiver_base_url' => 'https://bridge.example.com']);
                },
                // The exit code too: softening this finding to a warning would leave the sentence as it is.
                // The providers it lists are not a subject; `InstallEndpointUrlsCheckTest` derives those.
                subjects: ['exit: 1', "bridge.receiver_base_url 'https://bridge.example.com' composes a receiver URL that reaches NO route in THIS application"],
            ),
            new GoldenFixture(
                'default-agent-has-no-config',
                function (GoldenInstall $i): void {
                    $i->bootWithKanbanAgent();
                    config(['bridge.default_agent' => 'ghost-agent']);
                },
                subjects: ["BRIDGE_DEFAULT_AGENT 'ghost-agent' has no matching config"],
            ),
        ];
    }
}
