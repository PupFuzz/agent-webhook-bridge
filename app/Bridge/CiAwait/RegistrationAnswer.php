<?php

namespace App\Bridge\CiAwait;

use App\Models\CiAwait;
use DateTimeInterface;

/** What a registration's own evaluation of the head answers the seat; the instants are written as the seat reads them. */
final class RegistrationAnswer
{
    /** The await is stored and no read settled it. */
    public const WAITING = 'waiting';

    /** The await is gone: this call's read or a concurrent one claimed it. */
    public const SETTLED = 'settled';

    /** The await is stored, and a failure left the head unjudged or its event unwritten. */
    public const UNMEASURED = 'unmeasured';

    /** This install cannot read the repo, and the await is gone: the caller refuses the registration. */
    public const UNREADABLE = 'unreadable';

    private function __construct(
        public readonly string $state,
        public readonly ?int $pr,
        public readonly ?string $expiresAt = null,
        public readonly ?string $overdueAt = null,
        public readonly ?string $overdueBasis = null,
        public readonly ?string $overdueSentAt = null,
        public readonly ?int $runsTotal = null,
        public readonly ?int $runsCompleted = null,
        public readonly ?string $readError = null,
        public readonly ?string $readSkipped = null,
        public readonly ?string $retryNotBefore = null,
    ) {}

    public static function unmeasured(?int $pr, string $readError): self
    {
        return new self(self::UNMEASURED, $pr, readError: $readError);
    }

    public static function unreadable(?int $pr, ?string $readError): self
    {
        return new self(self::UNREADABLE, $pr, readError: $readError);
    }

    /** The await is gone; `$pr` is the one the caller sent. */
    public static function settled(?int $pr, HeadEvaluation $head, ?string $readSkipped, ?DateTimeInterface $retryNotBefore): self
    {
        return self::ofHead(self::SETTLED, $pr, null, $head, $head->error, $readSkipped, $retryNotBefore);
    }

    /** The await is still stored. */
    public static function stored(CiAwait $await, HeadEvaluation $head, ?string $readSkipped, ?DateTimeInterface $retryNotBefore): self
    {
        $error = in_array($await->id, $head->emitFailed, true)
            ? 'the await is stored and every run is terminal, but ci_settled could not be written to your inbox — the await is kept and the ci_await sweep emits it again'
            : $head->error;

        return self::ofHead($error === null ? self::WAITING : self::UNMEASURED, $await->pr, $await, $head, $error, $readSkipped, $retryNotBefore);
    }

    private static function ofHead(string $state, ?int $pr, ?CiAwait $await, HeadEvaluation $head, ?string $readError, ?string $readSkipped, ?DateTimeInterface $retryNotBefore): self
    {
        return new self(
            state: $state,
            pr: $pr,
            expiresAt: self::instant($await?->expires_at),
            overdueAt: self::instant($await?->overdue_at),
            overdueBasis: $await?->overdue_basis,
            overdueSentAt: self::instant($await?->overdue_sent_at),
            runsTotal: $head->runs === null ? null : count($head->runs),
            runsCompleted: $head->runs === null ? null : count(array_filter($head->runs, static fn (array $r): bool => $r['status'] === 'completed')),
            readError: $readError,
            readSkipped: $readSkipped,
            retryNotBefore: self::instant($retryNotBefore),
        );
    }

    private static function instant(?DateTimeInterface $at): ?string
    {
        return $at === null ? null : HeadRuns::instant($at);
    }
}
