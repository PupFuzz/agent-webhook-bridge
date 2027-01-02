<?php

namespace App\Bridge\Dispatch;

use RuntimeException;
use Throwable;

/** One agent's durable write failed: {@see DispatchService::dispatch()} goes on with the next agent, then throws `$cause`. */
final class DurableWriteFailed extends RuntimeException
{
    public function __construct(public readonly Throwable $cause)
    {
        parent::__construct('a durable write of one agent failed', previous: $cause);
    }
}
