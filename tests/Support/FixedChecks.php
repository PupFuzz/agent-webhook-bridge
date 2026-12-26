<?php

namespace Tests\Support;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\Finding;

/** A {@see Check} that yields exactly the findings it is given, and a minimal agent, for the runner's own tests. */
trait FixedChecks
{
    private function fixedCheck(string $id, Finding ...$findings): Check
    {
        return new class($id, $findings) implements Check
        {
            /** @param list<Finding> $findings */
            public function __construct(private string $id, private array $findings) {}

            public function id(): string
            {
                return $this->id;
            }

            public function run(CheckContext $ctx): iterable
            {
                return $this->findings;
            }
        };
    }

    private function agent(string $name): AgentConfig
    {
        return AgentConfig::fromArray($name, [
            'identity' => ['kanban_user_id' => 1],
            'subscriptions' => [],
        ]);
    }
}
