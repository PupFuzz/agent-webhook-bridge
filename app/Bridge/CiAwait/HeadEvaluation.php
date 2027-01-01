<?php

namespace App\Bridge\CiAwait;

use App\Bridge\Exceptions\CiRunsReadException;
use DateTimeInterface;

/** What one evaluation of an awaited head came to; `$read` says whether GitHub was asked. */
final class HeadEvaluation
{
    /**
     * @param  ?list<array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, status: string, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}>  $runs  null when no complete list was read
     * @param  bool  $unconfirmed  `$retryNotBefore` is for the read that confirms a 401 or 403, not a rate limit
     * @param  list<int>  $emitFailed  the awaits whose event could not be written
     */
    private function __construct(
        public readonly bool $read,
        public readonly ?array $runs = null,
        public readonly ?string $error = null,
        public readonly ?DateTimeInterface $retryNotBefore = null,
        public readonly bool $unreadable = false,
        public readonly bool $unconfirmed = false,
        public readonly array $emitFailed = [],
    ) {}

    public static function notRead(): self
    {
        return new self(read: false);
    }

    public static function heldUntil(DateTimeInterface $retryNotBefore, bool $unconfirmed): self
    {
        return new self(read: false, retryNotBefore: $retryNotBefore, unconfirmed: $unconfirmed);
    }

    public static function failed(CiRunsReadException $e, string $error): self
    {
        return new self(read: true, error: $error, retryNotBefore: $e->retryNotBefore);
    }

    /** @param  list<int>  $emitFailed */
    public static function unreadable(string $error, array $emitFailed): self
    {
        return new self(read: true, error: $error, unreadable: true, emitFailed: $emitFailed);
    }

    /**
     * @param  list<array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, status: string, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}>  $runs
     * @param  list<int>  $emitFailed
     */
    public static function answered(array $runs, array $emitFailed): self
    {
        return new self(read: true, runs: $runs, emitFailed: $emitFailed);
    }
}
