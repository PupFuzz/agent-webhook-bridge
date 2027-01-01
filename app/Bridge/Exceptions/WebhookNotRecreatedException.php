<?php

namespace App\Bridge\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The old webhook was deleted and the new one could not be created, so the board may have none.
 * {@see self::$cause} can carry an upstream response body: it is for a redactor, and this
 * exception's own message never repeats it.
 */
final class WebhookNotRecreatedException extends RuntimeException
{
    public function __construct(public readonly Throwable $cause)
    {
        parent::__construct('the old webhook was deleted, but the new one could not be created', previous: $cause);
    }
}
