<?php

namespace App\Http\Middleware;

use App\Bridge\Http\WebhookRefusal;
use App\Bridge\Http\WebhookRefusalCause;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reject oversize bodies with 413 BEFORE the HMAC middleware reads + hashes
 * them, so an attacker can't make the receiver HMAC-compute over a multi-MB
 * payload only to reject the signature. Checks the operator-supplied
 * Content-Length first (cheap), then the actual body length (belt-and-braces
 * in case the header lies/is missing).
 *
 * The refusal is logged by {@see WebhookRefusal} with the size and the cap: neither GitHub nor
 * kanban-board retries a 413, so without the line a refused delivery leaves no trace on the
 * bridge at all.
 */
class EnvelopeSizeLimit
{
    public function handle(Request $request, Closure $next): Response
    {
        $max = (int) config('bridge.max_body_bytes');

        $contentLength = (int) $request->server('CONTENT_LENGTH', '0');
        if ($contentLength > $max) {
            return $this->tooLarge($request, $contentLength, $max);
        }

        $bytes = strlen($request->getContent());
        if ($bytes > $max) {
            return $this->tooLarge($request, $bytes, $max);
        }

        return $next($request);
    }

    private function tooLarge(Request $request, int $bytes, int $max): Response
    {
        return WebhookRefusal::respond($request, WebhookRefusalCause::BodyTooLarge, 'body_too_large', 413, [
            'bytes' => $bytes,
            'max_bytes' => $max,
        ]);
    }
}
