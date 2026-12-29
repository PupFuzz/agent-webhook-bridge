<?php

namespace App\Bridge\Check;

/** The ends of a fix that more than one check prints for a setting in `.env`. */
final class EnvRemedy
{
    /** The receiver writes the bridge's files, so a command run as another user leaves files it cannot rewrite. */
    public const RECEIVER_USER = 'the user the receiver runs as';

    public const AS_RECEIVER_USER = ' as '.self::RECEIVER_USER;

    /** An edit to `.env` does nothing on an install whose config is cached. */
    public const RELOAD = 'run `php artisan config:cache` again if the config is cached, and re-run bridge:check';

    /** The same, for a fix that goes on after the setting. */
    public const IN_ENV = ' in .env (then `php artisan config:cache` if cached)';

    public const CACHE_STORE = 'make the cache store that CACHE_STORE in .env names answer (its server, table or directory), then re-run bridge:check';
}
