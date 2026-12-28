<?php

namespace Tests\Feature\Classifiers;

use App\Bridge\Classifiers\CoordinationClassifier;
use App\Bridge\Dispatch\Actor;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Dispatch\ClassifyResult;
use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Support\AgentConfig;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The rules the coord-card families share, driven through the classifier over every family:
 * which issue payloads are readable, when `writeback.json` is read, and which issues have a
 * card at all. Each family's own rules are in its own CoordinationCard*ClassifierTest.
 */
class CoordCardFamiliesTest extends TestCase
{
    private const FAMILIES = ['coord-card-create', 'coord-card-move', 'coord-card-relane'];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/coordfamilies-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['bridge.config_dir' => $this->dir, 'bridge.secret_dir' => $this->dir]);
        $this->writeMapping('all');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function writeMapping(string $population): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['org/coord' => [
                'board_id' => 8, 'stages' => ['opened' => 50], 'issue_population' => $population,
                'create_coord_cards' => true, 'move_coord_cards' => true,
                'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 99,
                'coord_card_lane_stage_ids' => ['now' => 40, 'later' => 42],
            ]],
        ]));
    }

    /** @param array<string, mixed> $payload */
    private function classify(string $eventType, array $payload, string $provider = 'github'): ClassifyResult
    {
        return (new CoordinationClassifier)->classify(new ClassifyContext(
            $eventType,
            $payload,
            new Actor(id: '99', name: null, isKnownAgent: false),
            $provider,
            'org/coord',
            AgentConfig::fromArray('me', [
                'identity' => ['github_user_id' => 99],
                'subscriptions' => [],
                'classifier' => ['class' => CoordinationClassifier::class, 'config' => ['families' => self::FAMILIES]],
            ]),
        ));
    }

    /** @return array<string, array{string, array<string, mixed>}> event type and the payload keys beside `issue` */
    public static function legs(): array
    {
        return [
            'create' => ['issues.opened', []],
            'retitle' => ['issues.edited', ['changes' => ['title' => ['from' => '[TASK] old']]]],
            'move' => ['issues.closed', []],
            'relane' => ['issues.labeled', ['label' => ['name' => 'stage:now']]],
        ];
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('legs')]
    public function test_an_issue_without_a_usable_number_emits_nothing(string $eventType, array $extra): void
    {
        $this->assertCount(1, $this->classify($eventType, ['issue' => ['number' => 4, 'title' => '[TASK] x']] + $extra)->targets);

        $this->assertSame([], $this->classify($eventType, $extra)->targets);
        $this->assertSame([], $this->classify($eventType, ['issue' => 'not-an-object'] + $extra)->targets);
        $this->assertSame([], $this->classify($eventType, ['issue' => ['title' => '[TASK] x']] + $extra)->targets);
        $this->assertSame([], $this->classify($eventType, ['issue' => ['number' => 'four', 'title' => '[TASK] x']] + $extra)->targets);
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('legs')]
    public function test_an_event_from_another_provider_emits_nothing(string $eventType, array $extra): void
    {
        $this->assertSame([], $this->classify($eventType, ['issue' => ['number' => 4, 'title' => '[TASK] x']] + $extra, 'kanban')->targets);
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('legs')]
    public function test_a_missing_writeback_config_emits_nothing(string $eventType, array $extra): void
    {
        File::delete($this->dir.'/writeback.json');

        $this->assertSame([], $this->classify($eventType, ['issue' => ['number' => 4, 'title' => '[TASK] x']] + $extra)->targets);
    }

    public function test_a_title_that_is_not_a_string_is_read_as_an_empty_one(): void
    {
        $target = $this->classify('issues.opened', ['issue' => ['number' => 4, 'title' => ['x'], 'html_url' => 7]])->targets[0];

        $this->assertSame([
            'repo' => 'org/coord',
            'issue_number' => 4,
            'sid' => null,
            'itype' => 'task',
            'title' => '',
            'issue_url' => '',
            'labels' => [],
        ], $target->payload);
    }

    public function test_a_retitle_to_an_empty_title_emits_nothing(): void
    {
        $payload = ['issue' => ['number' => 4, 'title' => ''], 'changes' => ['title' => ['from' => '[TASK] old']]];

        $this->assertSame([], $this->classify('issues.edited', $payload)->targets);
    }

    public function test_an_edit_that_changed_no_title_emits_nothing(): void
    {
        $payload = ['issue' => ['number' => 4, 'title' => '[TASK] x'], 'changes' => ['body' => ['from' => 'old text']]];

        $this->assertSame([], $this->classify('issues.edited', $payload)->targets);
    }

    public function test_a_non_prefixed_issue_is_relaned_under_population_all_only(): void
    {
        $payload = ['issue' => ['number' => 4, 'title' => 'plain'], 'label' => ['name' => 'stage:now']];

        $target = $this->classify('issues.labeled', $payload)->targets[0];
        $this->assertSame(['org/coord', 4, null, 'relane'], [$target->payload['repo'], $target->payload['issue_number'], $target->payload['sid'], $target->payload['disposition']]);

        $this->writeMapping('prefixed');
        $this->assertSame([], $this->classify('issues.labeled', $payload)->targets);
    }

    public function test_a_move_carries_the_issues_labels_lowercased(): void
    {
        $target = $this->classify('issues.closed', ['issue' => ['number' => 4, 'title' => '[TASK] x', 'labels' => [['name' => 'Stage:Now'], ['name' => ''], 'bare']]])->targets[0];

        $this->assertSame(['stage:now'], $target->payload['labels']);
    }

    public function test_an_event_no_family_acts_on_does_not_read_the_writeback_config(): void
    {
        File::put($this->dir.'/writeback.json', '{');

        $this->assertSame([], $this->classify('issues.labeled', ['issue' => ['number' => 4, 'title' => '[TASK] x'], 'label' => ['name' => 'topic']])->targets);

        $this->expectException(ConfigException::class);
        $this->classify('issues.labeled', ['issue' => ['number' => 4, 'title' => '[TASK] x'], 'label' => ['name' => 'stage:now']]);
    }
}
