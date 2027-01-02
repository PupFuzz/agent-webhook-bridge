<?php

namespace App\Bridge\Dispatch;

use RuntimeException;
use Throwable;

/**
 * A durable write of one agent failed, which says nothing about the next agent: the one failure
 * after which {@see DispatchService::dispatch()} goes on. It never leaves that method, which
 * throws `$cause`.
 */
final class DurableWriteFailed extends RuntimeException
{
    public function __construct(public readonly Throwable $cause)
    {
        parent::__construct($cause->getMessage(), previous: $cause);
    }
}
