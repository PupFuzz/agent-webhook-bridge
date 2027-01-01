<?php

namespace Tests\Support\CheckGolden;

/** What `bridge:check` reports for each agent, and for the identities agents share. */
final class AgentFixtures
{
    private const MALFORMED_YAML = "subscriptions: [\n";

    private const MISSING_CLASSIFIER_YAML = GoldenInstall::KANBAN_AGENT_YAML
        ."classifier:\n  class: App\\Bridge\\Classifiers\\NoSuchClassifier\n";

    /** @return list<GoldenFixture> */
    public static function all(): array
    {
        return [...self::loading(), ...self::settings()];
    }

    /** @return list<GoldenFixture> */
    private static function loading(): array
    {
        return [
            new GoldenFixture(
                'agent-yaml-malformed',
                fn (GoldenInstall $i) => $i->boot()->agent('prod-agent', self::MALFORMED_YAML),
                subjects: ['is not valid YAML'],
            ),
            new GoldenFixture(
                'agent-classifier-missing',
                fn (GoldenInstall $i) => $i->boot()->agent('prod-agent', self::MISSING_CLASSIFIER_YAML),
                subjects: ['classifier class App\Bridge\Classifiers\NoSuchClassifier not found'],
            ),
            // An agent that cannot be read must not end the run for the next one, and each agent's
            // lines stay together.
            new GoldenFixture(
                'agents-aborted-beside-a-healthy-one',
                fn (GoldenInstall $i) => $i->bootWithKanbanAgent()
                    ->agent('alpha-agent', self::MALFORMED_YAML)
                    ->agent('beta-agent', self::MISSING_CLASSIFIER_YAML),
                subjects: [
                    'FAIL: agent config alpha-agent: ',
                    'agent beta-agent: classifier class App\Bridge\Classifiers\NoSuchClassifier not found',
                    'agent config ok: prod-agent',
                ],
            ),
            new GoldenFixture(
                'no-agent-configs',
                fn (GoldenInstall $i) => $i->boot(),
                subjects: ['this install has no agent config files (no *.yml in the config dir)'],
            ),
        ];
    }

    /** @return list<GoldenFixture> */
    private static function settings(): array
    {
        return [
            new GoldenFixture(
                'agent-missing-secret-and-token',
                fn (GoldenInstall $i) => $i->boot()->agent('prod-agent', GoldenInstall::CARD_MOVE_AGENT_YAML),
                subjects: [
                    'github:owner/repo has no secret at',
                    'github API token not readable at',
                ],
            ),
            new GoldenFixture(
                'agent-channel-socket-parent-missing',
                fn (GoldenInstall $i) => $i->boot()->agent('prod-agent', GoldenInstall::KANBAN_AGENT_YAML
                    ."channel:\n  socket: ".$i->path('no-such-dir/agent.sock')."\n"),
                subjects: ['channel.socket parent dir'],
            ),
            new GoldenFixture(
                'agent-channel-http-no-port',
                fn (GoldenInstall $i) => $i->boot()->agent('prod-agent', GoldenInstall::KANBAN_AGENT_YAML
                    ."channel:\n  url: http://127.0.0.1/push\n"),
                subjects: ['has no explicit port — cannot liveness-probe the HTTP channel'],
            ),
            // Two classifier settings that are parsed only when used, so this command is the first to
            // report a bad value in them.
            new GoldenFixture(
                'agent-ci-failure-patterns-and-wake-membership',
                fn (GoldenInstall $i) => $i->boot()->agent('prod-agent', GoldenInstall::GITHUB_AGENT_YAML
                    ."classifier:\n  class: App\\Bridge\\Classifiers\\CoordinationClassifier\n"
                    ."  config:\n    families: [coord-message, impl-ci-wake]\n"
                    ."    ci_failure_workflow_patterns: [\"Laravel Tests\"]\n"
                    ."    wake_membership: [to_me]\n"),
                subjects: [
                    'classifier.config.ci_failure_workflow_patterns',
                    'classifier.config.wake_membership',
                ],
            ),
            // The count is zero on purpose: the file has no `shared_identities` key, so this is a file
            // that is present and lists nobody. The docblock of `SharedIdentitiesCheck` says so too and
            // names the test of a count above zero; change both together.
            new GoldenFixture(
                'shared-identities-present',
                fn (GoldenInstall $i) => $i->bootWithKanbanAgent()
                    ->json('shared-identities.json', ['shared-account' => ['kanban_user_id' => 137]]),
                subjects: ['shared-identities.json: 0 shared account(s)'],
            ),
        ];
    }
}
