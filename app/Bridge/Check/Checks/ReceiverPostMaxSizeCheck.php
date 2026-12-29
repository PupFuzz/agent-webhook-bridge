<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\EnvRemedy;
use App\Bridge\Exceptions\UnreadableFileException;
use App\Bridge\Http\WebhookRefusalCause;
use App\Bridge\Support\Finding;
use App\Bridge\Support\ReceiverPhpLimits;
use App\Bridge\Support\RedactedErrorText;

/**
 * Is the WEB SAPI's `post_max_size` at least `bridge.max_body_bytes`? (card#12576)
 *
 * `bridge:check` is the step every update runs (`CLAUDE_DEPLOYMENT.md` § Update an existing
 * install), so this is where an install learns that a raised body cap and its PHP disagree. Below
 * the cap, `post_max_size` is the limit that applies: Laravel's global `ValidatePostSize` refuses
 * a larger delivery with 413 before the webhook route is bound, under every web SAPI. It WARNS and
 * never fails: smaller deliveries still arrive, and the remedy is the operator's ini edit.
 *
 * THE VALUE IS THE ONE THE RECEIVER RECORDED ({@see ReceiverPhpLimits}), never this CLI process's
 * `ini_get()`: the CLI loads a different php.ini, and a pool or vhost override applies only inside
 * the web request. No record yet — the first update that ships this, before a webhook arrives — is
 * `unvalidated`, worded UNMEASURED, with the commands that read the value by hand. A value of `0`
 * or below is PHP's "no limit" (measured for `0` and `-1` under FPM 8.5).
 */
final class ReceiverPostMaxSizeCheck implements Check
{
    private const MIB = 1048576;

    public function id(): string
    {
        return 'install.receiver_post_max_size';
    }

    /**
     * @return iterable<Finding>
     */
    public function run(CheckContext $ctx): iterable
    {
        $cap = (int) config('bridge.max_body_bytes');
        $minimum = (int) ceil($cap / self::MIB).'M';

        try {
            $record = ReceiverPhpLimits::read();
        } catch (UnreadableFileException $e) {
            yield Finding::unvalidated('receiver post_max_size: UNMEASURED — this user cannot read the record that the web PHP writes of its limits')
                ->withRemedy('re-run bridge:check as '.EnvRemedy::RECEIVER_USER.', who writes that record')
                ->withDetail(RedactedErrorText::of($e));

            return;
        }
        $raw = $record['ini']['post_max_size'] ?? null;
        if ($record === null || $raw === null) {
            yield Finding::unvalidated("receiver post_max_size: UNMEASURED — the web PHP has not recorded its limits yet; it must be at least {$minimum}")
                ->withRemedy('re-run bridge:check after the next webhook delivery')
                ->withDetail("to read it now: `php-fpmX.Y -i | grep -E '^(Loaded Configuration File|post_max_size)'` with the version of your pool, then `sudo grep -rn post_max_size /etc/php/*/fpm/`, because a pool's php_admin_value or php_value wins (mod_php: the apache2 php.ini and the vhost). If this line stays after a delivery, the log says why (`could not record the web PHP limits`)");

            return;
        }

        $where = "{$record['sapi']}, PHP {$record['php_version']}, recorded {$record['recorded_at']}";
        if (preg_match('/\A\s*[+-]?\d+\s*[kKmMgG]?\s*\z/', $raw) !== 1) {
            yield Finding::unvalidated("receiver post_max_size: UNMEASURED — the web PHP reported post_max_size '{$raw}', which this check cannot read as a size")
                ->withRemedy("write post_max_size as a whole number of bytes, K, M or G, at least {$minimum}, {$this->remedy($record)}")
                ->withDetail($where);

            return;
        }
        $bytes = ini_parse_quantity($raw);
        if ($bytes <= 0) {
            yield Finding::ok("receiver post_max_size: {$raw} (no limit) in the web PHP ({$where})");

            return;
        }
        if ($bytes >= $cap) {
            yield Finding::ok("receiver post_max_size: {$raw} ({$bytes} B) ≥ bridge.max_body_bytes {$cap} B in the web PHP ({$where})");

            return;
        }

        $refusal = WebhookRefusalCause::PostMaxSizeExceeded->value;
        yield Finding::warn("receiver post_max_size: {$raw} ({$bytes} B) in the web PHP is below bridge.max_body_bytes {$cap} B, so a delivery over it is refused with 413 before the bridge reads it, and the sender does not retry it")
            ->withRemedy("raise post_max_size to at least {$minimum} {$this->remedy($record)}")
            ->withDetail("{$where}. The receiver's log names such refusals, up to a rate limit, as `bridge receiver: 413 {$refusal}`");
    }

    /**
     * Where to make the edit, and what to reload, for the SAPI that recorded the value.
     *
     * @param  array{sapi: string, php_version: string, ini_file: ?string}  $record
     */
    private function remedy(array $record): string
    {
        $ini = $record['ini_file'] ?? 'the php.ini that SAPI loads';
        $v = $record['php_version'];

        // The finding judges the record, and only a served webhook rewrites it.
        return match ($record['sapi']) {
            'fpm-fcgi' => "in {$ini}, or in the file that overrides it (`sudo grep -rn post_max_size /etc/php/{$v}/fpm/` lists every place; a pool's php_admin_value or php_value wins), then `sudo systemctl reload php{$v}-fpm`",
            'apache2handler' => "in {$ini}, or in the vhost or .htaccess if one sets php_value post_max_size, which overrides the ini, then `sudo systemctl reload apache2`",
            default => "in {$ini} (SAPI {$record['sapi']}), or wherever that SAPI overrides it, then reload that server",
        }.'; re-run bridge:check after the next webhook delivery, which records the new limit';
    }
}
