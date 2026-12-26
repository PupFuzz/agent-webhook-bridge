<?php

namespace Tests\Support;

use App\Bridge\Adapters\EventDto;
use App\Bridge\Dispatch\DispatchService;
use App\Bridge\Dispatch\IntentLog;
use App\Bridge\Support\AgentRegistry;
use App\Bridge\Support\ClassifierResolver;
use App\Bridge\Support\HandlerRegistry;
use App\Bridge\Support\SubscriptionRegistry;
use Illuminate\Support\Facades\File;
use Tests\Fixtures\HandlerRecorder;

/**
 * A {@see DispatchService} over an empty config dir. The using class writes its agents into
 * `$this->dir`.
 */
trait DispatchHarness
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        ClassifierResolver::flush();
        HandlerRecorder::reset();
        $this->dir = TempPath::unique('dispatch');
        File::ensureDirectoryExists($this->dir);
        config(['bridge.config_dir' => $this->dir]);
    }

    protected function tearDown(): void
    {
        ClassifierResolver::flush();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function dispatcher(?IntentLog $intentLog = null, ?HandlerRegistry $handlers = null): DispatchService
    {
        $subs = new SubscriptionRegistry($this->dir);

        return new DispatchService(
            $subs,
            AgentRegistry::fromAgentConfigs($subs->agentConfigs(), AgentRegistry::loadSharedIdentities($this->dir)),
            $handlers ?? new HandlerRegistry,
            $intentLog ?? new IntentLog,
        );
    }

    private function dto(string $deliveryId = 'evt-1', ?string $actorId = '999'): EventDto
    {
        return new EventDto(deliveryId: $deliveryId, scopeId: '5', eventType: 'task.created', actorId: $actorId);
    }

    private function inboxCount(): int
    {
        $path = $this->dir.'/state/inbox.jsonl';

        return File::exists($path) ? count(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0;
    }
}
