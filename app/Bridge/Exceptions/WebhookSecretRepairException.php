<?php

namespace App\Bridge\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A webhook without its secret file was not repaired: the file is still absent or blank.
 * {@see self::$cause} can carry an upstream response body: it is for a redactor, and this
 * exception's own message never repeats it.
 */
final class WebhookSecretRepairException extends RuntimeException
{
    private function __construct(string $message, public readonly Throwable $cause)
    {
        parent::__construct($message, previous: $cause);
    }

    public static function notConfirmed(Throwable $cause): self
    {
        return new self('the board did not confirm the new secret', $cause);
    }

    public static function notWritten(Throwable $cause): self
    {
        return new self('the board has a new secret, but it could not be written here', $cause);
    }
}
