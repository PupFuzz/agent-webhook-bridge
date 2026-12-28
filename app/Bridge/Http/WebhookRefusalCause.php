<?php

namespace App\Bridge\Http;

use App\Bridge\Support\WebhookSecretFailure;

/**
 * Why the receiver refused a delivery, for the causes that are not a secret-file fault: those
 * are {@see WebhookSecretFailure}'s cases, and {@see WebhookRefusal} takes both.
 */
enum WebhookRefusalCause: string
{
    /** PHP's own `post_max_size`, enforced by the framework before a route is bound. */
    case PostMaxSizeExceeded = 'post_max_size_exceeded';

    case BodyTooLarge = 'body_too_large';

    case InvalidProvider = 'invalid_provider';

    case UnknownProvider = 'unknown_provider';

    case InvalidScope = 'invalid_scope';

    case SigMismatch = 'sig_mismatch';

    case InvalidEnvelope = 'invalid_envelope';

    case ScopeMismatch = 'scope_mismatch';
}
